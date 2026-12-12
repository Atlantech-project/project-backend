<?php

use App\Modules\AiBridge\Completion\CompletionHandler;
use App\Modules\AiBridge\Completion\CompletionHandlers;
use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\CompletionSource;
use App\Modules\AiBridge\Completion\ResultPoller;
use App\Modules\AiBridge\Completion\RunOutcome;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\AiBridge\Services\StaleRunSweeper;
use App\Modules\Learning\Models\DriftMeasurement;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * P3-I3: the poller is the safety net for lost C-06 messages and for runs the stale sweep failed (CT-14, AIBD-039).
 */

/**
 * Records the drift rows the poller brings.
 */
class RecordingDriftHandler implements CompletionHandler
{
    /** @var list<CompletionMessage> */
    public static array $handled = [];

    public function handle(CompletionMessage $completion, ?RunOutcome $outcome): void
    {
        self::$handled[] = $completion;
    }
}

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    config(['ai.completion_poll_grace_seconds' => 5, 'ai.run_stale_after_seconds' => 1800]);
    RecordingDriftHandler::$handled = [];
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

it('handles a finished run whose message never came, once the grace period is over', function () {
    $old = Part1Run::factory()->create(['status' => RunStatus::Done, 'outcome' => 'WINDOWS_FOUND', 'finished_at' => now()->subSeconds(6)]);
    $young = Part1Run::factory()->create(['status' => RunStatus::Done, 'outcome' => 'WINDOWS_FOUND', 'finished_at' => now()->subSeconds(2)]);
    $running = Part1Run::factory()->create(['status' => RunStatus::Running, 'started_at' => now()->subMinute()]);

    expect(app(ResultPoller::class)->poll())->toBe(1)
        ->and($old->fresh()->result_handled_at)->not->toBeNull()
        ->and($young->fresh()->result_handled_at)->toBeNull()
        ->and($running->fresh()->result_handled_at)->toBeNull()
        ->and(AuditLog::query()->where('entity_type', 'part1_runs')->where('entity_id', $old->id)->sole()->after_state['source'])->toBe('POLLER');

    $this->travel(4)->seconds();

    expect(app(ResultPoller::class)->poll())->toBe(1)
        ->and(app(ResultPoller::class)->poll())->toBe(0);
});

it('takes every finished status of a solve, ERROR included', function () {
    $solves = collect(['OPTIMAL', 'FEASIBLE', 'INFEASIBLE', 'ERROR'])
        ->map(fn (string $status) => SolverRun::factory()->create(['status' => $status, 'finished_at' => now()->subMinute()]));

    expect(app(ResultPoller::class)->poll())->toBe(4)
        ->and($solves->every(fn (SolverRun $run): bool => $run->fresh()->result_handled_at !== null))->toBeTrue();
});

it('shows a run failed by the stale sweep as failed, with TIMEOUT', function () {
    $failed = [];
    Event::listen(AiRunFailed::class, function (AiRunFailed $event) use (&$failed) {
        $failed[] = $event;
    });
    $run = Part1Run::factory()->create(['status' => RunStatus::Running, 'started_at' => now()->subSeconds(1801)]);
    $solve = SolverRun::factory()->create(['status' => 'RUNNING', 'started_at' => now()->subSeconds(1801)]);
    app(StaleRunSweeper::class)->sweep();
    $this->travel(6)->seconds();

    expect(app(ResultPoller::class)->poll())->toBe(2)
        ->and($run->fresh()->result_handled_at)->not->toBeNull()
        ->and($failed)->toHaveCount(2)
        ->and($failed[0]->runType)->toBe(RunJobType::Part1Run)
        ->and($failed[0]->source)->toBe(CompletionSource::Poller)
        ->and($failed[1]->runType)->toBe(RunJobType::Part2Solve)
        ->and($failed[1]->errorCategory)->toBe('TIMEOUT');
});

it('brings drift rows that nobody notified to the PART3_EVALUATION handler, once it exists', function () {
    $drifted = DriftMeasurement::factory()->create(['metric_value' => 0.9, 'threshold' => 0.2]);
    DriftMeasurement::factory()->create(['metric_value' => 0.1, 'threshold' => 0.2]);
    DriftMeasurement::factory()->create(['metric_value' => 0.9, 'threshold' => 0.2, 'notified_at' => now()]);

    expect(app(ResultPoller::class)->poll())->toBe(0);

    app(CompletionHandlers::class)->register(CompletionJobType::Part3Evaluation, RecordingDriftHandler::class);

    expect(app(ResultPoller::class)->poll())->toBe(1)
        ->and(RecordingDriftHandler::$handled[0]->field('drift_measurement_ids'))->toBe([$drifted->id]);
});

it('runs as ai:poll-results, scheduled every thirty seconds without overlapping', function () {
    $this->artisan('ai:poll-results')->expectsOutputToContain('Completions handled: 0.')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'ai:poll-results'));

    expect($event)->not->toBeNull()
        ->and($event->repeatSeconds)->toBe(30)
        ->and($event->withoutOverlapping)->toBeTrue();
});
