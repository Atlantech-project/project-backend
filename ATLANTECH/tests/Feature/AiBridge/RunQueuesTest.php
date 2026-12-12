<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Baplie\Enums\BaplieParseRunSource;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Baplie\Services\BaplieParseQueue;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Enums\SolverRunTriggerType;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\SolverRunQueue;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Yard\Enums\TerminalRecommendationDecision;
use App\Modules\Yard\Enums\TerminalRecommendationLifecycleStatus;
use App\Modules\Yard\Models\TerminalRecommendation;
use App\Modules\Yard\Models\YardPlacementItem;
use App\Modules\Yard\Models\YardRun;
use App\Modules\Yard\Services\YardRunQueue;
use Illuminate\Support\Facades\DB;

/*
 * P3-I2: the run helpers of Part 2 (CT-10), yard placement (CT-11, CT-17 §8) and BAPLIE parse (CT-12).
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->fake = AiJobPublisher::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
});

afterEach(function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::rollBack();
    DB::disconnect();
});

function queueSolve(array $triggers): ?SolverRun
{
    return DB::transaction(fn () => app(SolverRunQueue::class)->queue($triggers, now(), now()->addDays(3)));
}

/**
 * @return list<string> The audit actions written for one row, oldest first.
 */
function auditActions(string $table, ?int $id): array
{
    return AuditLog::query()->where('entity_type', $table)->where('entity_id', $id)->orderBy('id')
        ->pluck('action')->map(fn (AuditLogAction $action): string => $action->value)->all();
}

function solverVersionSetting(): void
{
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
}

it('queues a solve with the configured version, the winning trigger type and the MANUAL user', function () {
    solverVersionSetting();

    $run = queueSolve([Part2Trigger::newRequest([1, 2]), Part2Trigger::manual([3], $this->staff->id)])->fresh();

    expect($run->status)->toBe(SolverRunStatus::Queued)
        ->and($run->solver_version)->toBe('cp-sat-9')
        ->and($run->trigger_type)->toBe(SolverRunTriggerType::Manual)
        ->and($run->triggered_by)->toBe($this->staff->id)
        ->and($this->fake->published(AiJobType::Part2Solve))->toHaveCount(1)
        ->and($this->fake->published(AiJobType::Part2Solve)[0]['run_id'])->toBe($run->id)
        ->and(auditActions('solver_runs', $run->id))->toBe(['CREATE'])
        ->and(AuditLog::query()->where('entity_type', 'solver_runs')->where('entity_id', $run->id)->value('actor_id'))->toBe($this->staff->id);
});

it('refuses a second solve while one is QUEUED or RUNNING', function (SolverRunStatus $status) {
    solverVersionSetting();
    SolverRun::factory()->create(['status' => $status]);

    expect(queueSolve([Part2Trigger::newRequest([1])]))->toBeNull()
        ->and(SolverRun::query()->count())->toBe(1)
        ->and(AiJobDispatch::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('entity_type', 'solver_runs')->count())->toBe(0);
    $this->fake->assertNothingPublished();
})->with([SolverRunStatus::Queued, SolverRunStatus::Running]);

it('queues a yard run for a regeneration: old runs REPLACED, items deleted, the result and decision reset', function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    $recommendation = TerminalRecommendation::factory()->create([
        'decision' => TerminalRecommendationDecision::Rejected,
        'decided_by' => $this->staff->id,
        'decided_at' => now(),
    ]);
    $recommendation->forceFill(['lifecycle_status' => TerminalRecommendationLifecycleStatus::YardRecRejected])->save();
    $old = YardRun::factory()->create(['terminal_recommendation_id' => $recommendation->id, 'status' => RunStatus::Running]);
    YardPlacementItem::factory()->create(['terminal_recommendation_id' => $recommendation->id]);

    $run = DB::transaction(fn () => app(YardRunQueue::class)->queue($recommendation, 311, $this->staff));

    $recommendation->refresh();

    expect($old->fresh()->status)->toBe(RunStatus::Replaced)
        ->and($run->status)->toBe(RunStatus::Queued)
        ->and(YardPlacementItem::query()->where('terminal_recommendation_id', $recommendation->id)->count())->toBe(0)
        ->and($recommendation->lifecycle_status)->toBe(TerminalRecommendationLifecycleStatus::YardRecRequested)
        ->and($recommendation->decision)->toBe(TerminalRecommendationDecision::Pending)
        ->and($recommendation->decided_by)->toBeNull()
        ->and($this->fake->published(AiJobType::YardPlacement)[0]['payload'])
        ->toEqual(['terminal_recommendation_id' => $recommendation->id, 'operational_plan_id' => 311])
        ->and(auditActions('yard_runs', $old->id))->toBe(['UPDATE'])
        ->and(auditActions('yard_runs', $run->id))->toBe(['CREATE'])
        ->and(auditActions('terminal_recommendations', $recommendation->id))->toBe(['UPDATE'])
        ->and(AuditLog::query()->where('entity_type', 'yard_placement_items')->sole()->before_state)
        ->toEqual(['terminal_recommendation_id' => $recommendation->id, 'deleted_items' => 1]);
});

it('sends the run an upload created, without a new run or audit row', function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    $file = BaplieFile::factory()->create();
    $uploaded = BaplieParseRun::factory()->create(['baplie_file_id' => $file->id, 'triggered_by' => $this->staff->id]);
    $audits = AuditLog::query()->count();

    $dispatch = DB::transaction(fn () => app(BaplieParseQueue::class)->queueUploaded($uploaded));

    expect($dispatch->run_id)->toBe($uploaded->id)
        ->and(BaplieParseRun::query()->where('baplie_file_id', $file->id)->count())->toBe(1)
        ->and($uploaded->fresh()->status)->toBe(RunStatus::Queued)
        ->and(AuditLog::query()->count())->toBe($audits)
        ->and($this->fake->published(AiJobType::BaplieParse)[0])
        ->toMatchArray(['run_id' => $uploaded->id, 'triggered_by_user_id' => $this->staff->id]);
});

it('refuses to send an upload run that is no longer QUEUED', function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    $run = BaplieParseRun::factory()->create(['baplie_file_id' => BaplieFile::factory(), 'triggered_by' => $this->staff->id, 'status' => RunStatus::Replaced]);

    expect(fn () => DB::transaction(fn () => app(BaplieParseQueue::class)->queueUploaded($run)))
        ->toThrow(LogicException::class, 'Only a QUEUED parse run');
    $this->fake->assertNothingPublished();
});

it('queues a parse run and marks the older run of the file REPLACED', function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    $file = BaplieFile::factory()->create();
    $old = BaplieParseRun::factory()->create(['baplie_file_id' => $file->id]);

    $run = DB::transaction(fn () => app(BaplieParseQueue::class)->queue($file, BaplieParseRunSource::StagedPayload, $this->staff));

    expect($old->fresh()->status)->toBe(RunStatus::Replaced)
        ->and($run->status)->toBe(RunStatus::Queued)
        ->and($this->fake->published(AiJobType::BaplieParse)[0])
        ->toMatchArray(['run_id' => $run->id, 'triggered_by_user_id' => $this->staff->id])
        ->and(auditActions('baplie_parse_runs', $old->id))->toBe(['UPDATE'])
        ->and(auditActions('baplie_parse_runs', $run->id))->toBe(['CREATE']);
});
