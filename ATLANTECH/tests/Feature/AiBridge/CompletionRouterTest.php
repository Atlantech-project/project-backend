<?php

use App\Modules\AiBridge\Completion\CompletionHandler;
use App\Modules\AiBridge\Completion\CompletionHandlers;
use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\CompletionRouter;
use App\Modules\AiBridge\Completion\CompletionSource;
use App\Modules\AiBridge\Completion\CompletionValidator;
use App\Modules\AiBridge\Completion\InvalidCompletionMessage;
use App\Modules\AiBridge\Completion\RoutingResult;
use App\Modules\AiBridge\Completion\RunOutcome;
use App\Modules\AiBridge\Completion\ValidationCompletionHandler;
use App\Modules\AiBridge\Completion\ValidationResults;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Events\AiResultHandled;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
 * P3-I3: every completion is handled once (CT-14), whoever brings it, the consumer or the poller.
 */

/**
 * Records what it handles; throws while `$throw` is set.
 */
class RecordingCompletionHandler implements CompletionHandler
{
    /** @var list<array{CompletionMessage, RunOutcome|null}> */
    public static array $handled = [];

    public static bool $throw = false;

    public function handle(CompletionMessage $completion, ?RunOutcome $outcome): void
    {
        if (self::$throw) {
            throw new RuntimeException('handler failed');
        }

        self::$handled[] = [$completion, $outcome];
    }
}

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    // Only the bridge's own handler: the domain modules' handlers are not under test here.
    $handlers = new CompletionHandlers;
    $handlers->register(CompletionJobType::Validation, ValidationCompletionHandler::class);
    app()->instance(CompletionHandlers::class, $handlers);
    RecordingCompletionHandler::$handled = [];
    RecordingCompletionHandler::$throw = false;
    $this->events = [];
    Event::listen([AiResultHandled::class, AiRunFailed::class], fn (object $event) => $this->events[] = $event);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function finishedPart1Run(RunStatus $status = RunStatus::Done): Part1Run
{
    return Part1Run::factory()->create([
        'status' => $status,
        'outcome' => $status === RunStatus::Done ? 'WINDOWS_FOUND' : null,
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
    ]);
}

function part1Completion(Part1Run $run, array $fields = []): CompletionMessage
{
    return app(CompletionValidator::class)->parse(completionJson(['run_id' => $run->id] + $fields));
}

it('handles a finished run once, audits the claim and dispatches the event after the commit', function () {
    app(CompletionHandlers::class)->register(CompletionJobType::Part1Run, RecordingCompletionHandler::class);
    $run = finishedPart1Run();
    $completion = part1Completion($run);

    expect(app(CompletionRouter::class)->route($completion))->toBe(RoutingResult::Handled)
        ->and($run->fresh()->result_handled_at)->not->toBeNull()
        ->and(RecordingCompletionHandler::$handled)->toHaveCount(1)
        ->and(RecordingCompletionHandler::$handled[0][1]->outcome)->toBe('WINDOWS_FOUND');

    $audit = AuditLog::query()->where('entity_type', 'part1_runs')->where('entity_id', $run->id)->sole();
    expect($audit->action)->toBe(AuditLogAction::Update)
        ->and($audit->actor_id)->toBeNull()
        ->and($audit->before_state)->toBe(['result_handled_at' => null])
        ->and($audit->after_state['source'])->toBe('MESSAGE')
        ->and($audit->after_state['job_id'])->toBe($completion->jobId)
        ->and($this->events)->toHaveCount(1)
        ->and($this->events[0])->toBeInstanceOf(AiResultHandled::class)
        ->and($this->events[0]->outcome)->toBe('WINDOWS_FOUND');
});

it('handles a run once when its message and the poller both bring it', function () {
    $run = finishedPart1Run();
    $router = app(CompletionRouter::class);
    $audits = AuditLog::query()->count();

    expect($router->route(part1Completion($run)))->toBe(RoutingResult::Handled)
        ->and($router->route(part1Completion($run)))->toBe(RoutingResult::Skipped)
        ->and($router->route(CompletionMessage::forRun(RunJobType::Part1Run, $run->id)))->toBe(RoutingResult::Skipped)
        ->and(AuditLog::query()->count())->toBe($audits + 1)
        ->and($this->events)->toHaveCount(1);
});

it('ignores a completion for a run that is not finished, or unknown', function (?RunStatus $status) {
    $runId = $status === null ? 999_999 : Part1Run::factory()->create(['status' => $status])->id;

    $result = app(CompletionRouter::class)->route(CompletionMessage::forRun(RunJobType::Part1Run, $runId));

    expect($result)->toBe(RoutingResult::Skipped)
        ->and(DB::table('part1_runs')->where('id', $runId)->value('result_handled_at'))->toBeNull()
        ->and($this->events)->toBe([]);
})->with([RunStatus::Queued, RunStatus::Running, RunStatus::Replaced, null]);

it('rolls the claim back with a failing handler, so the poller can try again', function () {
    app(CompletionHandlers::class)->register(CompletionJobType::Part1Run, RecordingCompletionHandler::class);
    Log::spy();
    $run = finishedPart1Run();
    $audits = AuditLog::query()->count();
    RecordingCompletionHandler::$throw = true;

    expect(app(CompletionRouter::class)->route(part1Completion($run)))->toBe(RoutingResult::Failed)
        ->and($run->fresh()->result_handled_at)->toBeNull()
        ->and(AuditLog::query()->count())->toBe($audits)
        ->and($this->events)->toBe([]);
    Log::shouldHaveReceived('error')->once();

    RecordingCompletionHandler::$throw = false;

    expect(app(CompletionRouter::class)->route(CompletionMessage::forRun(RunJobType::Part1Run, $run->id)))->toBe(RoutingResult::Handled);
});

it('marks a run handled when its job type has no handler yet, and says so', function () {
    Log::spy();
    $run = finishedPart1Run();

    expect(app(CompletionRouter::class)->route(part1Completion($run)))->toBe(RoutingResult::Handled)
        ->and($run->fresh()->result_handled_at)->not->toBeNull();
    Log::shouldHaveReceived('notice')->once();
});

it('reports a failed run with its error category', function () {
    $run = finishedPart1Run(RunStatus::Failed);

    app(CompletionRouter::class)->route(part1Completion($run, [
        'status' => 'FAILED', 'outcome' => null, 'error_category' => 'INTERNAL_ERROR', 'entry_window_proposal_id' => null,
    ]));

    expect($this->events)->toHaveCount(2)
        ->and($this->events[1])->toBeInstanceOf(AiRunFailed::class)
        ->and($this->events[1]->runType)->toBe(RunJobType::Part1Run)
        ->and($this->events[1]->errorCategory)->toBe('INTERNAL_ERROR')
        ->and($this->events[1]->source)->toBe(CompletionSource::Message);
});

it('de-duplicates VALIDATION by job_id and keeps the result for the officer', function () {
    $jobId = (string) Str::uuid();
    $message = completionJson([
        'job_type' => 'VALIDATION', 'job_id' => $jobId, 'run_id' => null, 'outcome' => 'VALID',
        'validation_result' => ['validation_type' => 'OVERRIDE', 'subject_id' => 7, 'valid' => true, 'violations' => []],
    ], ['entry_window_proposal_id']);
    $router = app(CompletionRouter::class);

    try {
        expect($router->route(app(CompletionValidator::class)->parse($message)))->toBe(RoutingResult::Handled)
            ->and($router->route(app(CompletionValidator::class)->parse($message)))->toBe(RoutingResult::Skipped)
            ->and(app(ValidationResults::class)->find($jobId))->toMatchArray(['status' => 'DONE', 'outcome' => 'VALID'])
            ->and(Redis::connection('ai')->ttl("ai:validation-result:{$jobId}"))->toBeGreaterThan(0)->toBeLessThanOrEqual(600);
    } finally {
        Redis::connection('ai')->del("ai:handled:{$jobId}", "ai:validation-result:{$jobId}");
    }
});

it('releases the job_id key when the handler fails, so the message can be handled again', function () {
    app(CompletionHandlers::class)->register(CompletionJobType::Part3Evaluation, RecordingCompletionHandler::class);
    $jobId = (string) Str::uuid();
    $completion = app(CompletionValidator::class)->parse(completionJson([
        'job_type' => 'PART3_EVALUATION', 'job_id' => $jobId, 'run_id' => null, 'outcome' => 'DRIFT_DETECTED',
        'drift_measurement_ids' => [41],
    ], ['entry_window_proposal_id']));
    $router = app(CompletionRouter::class);

    try {
        RecordingCompletionHandler::$throw = true;
        expect($router->route($completion))->toBe(RoutingResult::Failed);

        RecordingCompletionHandler::$throw = false;
        expect($router->route($completion))->toBe(RoutingResult::Handled)
            ->and($router->route($completion))->toBe(RoutingResult::Skipped)
            ->and(RecordingCompletionHandler::$handled)->toHaveCount(1);
    } finally {
        Redis::connection('ai')->del("ai:handled:{$jobId}");
    }
});

it('rejects a message that breaks the C-06 schema', function (string $message) {
    app(CompletionValidator::class)->parse($message);
})->throws(InvalidCompletionMessage::class)->with([
    'not JSON' => ['{not json'],
    'not an object' => ['[1, 2]'],
    'missing field' => [completionJson(without: ['worker_version'])],
    'extra field of another type' => [completionJson(['baplie_file_id' => 5])],
    'wrong outcome' => [completionJson(['outcome' => 'PARSED'])],
    'failed with an outcome' => [completionJson(['status' => 'FAILED', 'error_category' => 'TIMEOUT'])],
]);

it('accepts the three CT-14 examples', function (string $message) {
    expect(app(CompletionValidator::class)->parse($message))->toBeInstanceOf(CompletionMessage::class);
})->with([
    'PART1_RUN' => [completionJson(['run_id' => 812])],
    'PART2_SOLVE' => [completionJson(['job_type' => 'PART2_SOLVE', 'run_id' => 2302, 'outcome' => 'FIFO_FALLBACK', 'error_category' => 'TIMEOUT'], ['entry_window_proposal_id'])],
    'PART3_EVALUATION' => [completionJson(['job_type' => 'PART3_EVALUATION', 'run_id' => null, 'outcome' => 'DRIFT_DETECTED', 'drift_measurement_ids' => [41, 42]], ['entry_window_proposal_id'])],
]);
