<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\AiBridge\Messages\AiJob;
use App\Modules\AiBridge\Messages\ValidationMessage;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Publishing\EnvelopeValidator;
use App\Modules\AiBridge\Services\AiRunDispatcher;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Recommendation\Services\Part1RunQueue;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/*
 * P3-I2 "run row first": the run row and its dispatch commit with the change that caused them, and the job is pushed
 * only after that commit (CT-08 §5).
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    Redis::connection('ai')->del('queue:part1');
    $this->staff = makeUserWithRole(Role::PortStaff);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function part1Messages(): array
{
    return array_map(
        fn (string $message): array => json_decode($message, true, flags: JSON_THROW_ON_ERROR),
        Redis::connection('ai')->lrange('queue:part1', 0, -1),
    );
}

function approveCustoms(BerthingRequest $request, $actor, ?Closure $afterQueue = null): void
{
    app(BerthingRequestTransitions::class)->transition($request, S::CustomsApproved, $actor, 'POST /api/v1/test',
        alsoInTransaction: function (BerthingRequest $locked) use ($actor, $afterQueue): void {
            app(Part1RunQueue::class)->queue($locked, Part1RunReason::CustomsApproval, $actor);
            $afterQueue?->__invoke();
        });
}

it('commits status, run row and dispatch together and pushes one message after the commit', function () {
    $request = BerthingRequest::factory()->create(['status' => S::PreliminaryApproved])->refresh();
    $whileOpen = null;

    approveCustoms($request, $this->staff, function () use (&$whileOpen): void {
        $whileOpen = part1Messages();
    });

    $run = Part1Run::query()->where('berthing_request_id', $request->id)->sole();
    $dispatch = AiJobDispatch::query()->sole();
    $messages = part1Messages();

    expect($whileOpen)->toBe([])
        ->and($run->status)->toBe(RunStatus::Queued)
        ->and($request->fresh()->status)->toBe(S::CustomsApproved)
        ->and($messages)->toHaveCount(1)
        ->and($messages[0])->toMatchArray(['run_id' => $run->id, 'job_id' => $dispatch->last_job_id, 'triggered_by_user_id' => null])
        ->and($dispatch->send_count)->toBe(1)
        ->and($dispatch->last_sent_at)->not->toBeNull()
        ->and(AuditLog::query()->where('entity_type', 'part1_runs')->where('entity_id', $run->id)->sole())
        ->action->toBe(AuditLogAction::Create);
});

it('stores and sends nothing when the transaction rolls back', function () {
    $request = BerthingRequest::factory()->create(['status' => S::PreliminaryApproved])->refresh();
    $audits = AuditLog::query()->count();

    expect(fn () => approveCustoms($request, $this->staff, fn () => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class);

    expect($request->fresh()->status)->toBe(S::PreliminaryApproved)
        ->and(Part1Run::query()->count())->toBe(0)
        ->and(AiJobDispatch::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe($audits)
        ->and(part1Messages())->toBe([]);
});

it('marks the older run of the request REPLACED', function () {
    $request = BerthingRequest::factory()->create(['status' => S::CustomsApproved]);
    $old = Part1Run::factory()->create(['berthing_request_id' => $request->id, 'status' => RunStatus::Running]);

    $new = DB::transaction(fn () => app(Part1RunQueue::class)->queue($request, Part1RunReason::Recompute, $this->staff));

    $audit = AuditLog::query()->where('entity_type', 'part1_runs')->where('entity_id', $old->id)->sole();

    expect($old->fresh()->status)->toBe(RunStatus::Replaced)
        ->and($new->status)->toBe(RunStatus::Queued)
        ->and($audit->action)->toBe(AuditLogAction::Update)
        ->and($audit->actor_id)->toBe($this->staff->id)
        ->and($audit->before_state)->toBe(['status' => 'RUNNING'])
        ->and($audit->after_state)->toBe(['status' => 'REPLACED'])
        ->and(AuditLog::query()->where('entity_type', 'part1_runs')->where('entity_id', $new->id)->value('action'))->toBe(AuditLogAction::Create);
});

it('refuses without an open transaction, and for a job with no run row', function () {
    $validation = ValidationMessage::yardAdjustment(640, [['manifest_entry_id' => 1, 'yard_block_id' => 1, 'yard_slot_id' => null]], 41);

    expect(fn () => app(AiRunDispatcher::class)->queue($validation))->toThrow(LogicException::class, 'no run row');

    DB::rollBack();

    expect(fn () => app(AiRunDispatcher::class)->queue(new AiJob(AiJobType::Part1Run, 1, null, [])))
        ->toThrow(LogicException::class, 'same transaction');

    DB::beginTransaction();
});

it('keeps the committed run QUEUED when Redis cannot be reached', function () {
    app()->instance(AiJobPublisher::class, new class(app(EnvelopeValidator::class)) extends AiJobPublisher
    {
        protected function push(string $queue, string $message): void
        {
            throw new RedisException('Connection refused');
        }
    });
    $request = BerthingRequest::factory()->create(['status' => S::PreliminaryApproved])->refresh();

    approveCustoms($request, $this->staff);

    $dispatch = AiJobDispatch::query()->sole();

    expect($request->fresh()->status)->toBe(S::CustomsApproved)
        ->and(Part1Run::query()->sole()->status)->toBe(RunStatus::Queued)
        ->and($dispatch->send_count)->toBe(0)
        ->and($dispatch->last_sent_at)->toBeNull()
        ->and($dispatch->last_error)->toBe('Connection refused');
});

it('abandons a job that fails validation: never sent, logged as critical', function () {
    Log::spy();

    DB::transaction(fn () => app(AiRunDispatcher::class)->queue(new AiJob(AiJobType::Part1Run, 812, null, ['nope' => 1])));

    expect(AiJobDispatch::query()->sole()->abandoned_at)->not->toBeNull()
        ->and(part1Messages())->toBe([]);
    Log::shouldHaveReceived('critical')->once();
});
