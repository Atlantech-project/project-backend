<?php

use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Services\QueuedRunResender;
use App\Modules\AiBridge\Services\StaleRunSweeper;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\Part1RunQueue;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Yard\Models\YardRun;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/*
 * P3-I2 sweeper: lost jobs are sent again (DEC-11, CT-08 §5 rule 3) and stale RUNNING runs are failed (DEC-04).
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    Redis::connection('ai')->del('queue:part1');
    config(['ai.requeue_after_seconds' => 30, 'ai.run_stale_after_seconds' => 1800]);
});

afterEach(function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::rollBack();
    DB::disconnect();
});

function queuedPart1Run(): Part1Run
{
    $run = Part1Run::factory()->create(['status' => RunStatus::Replaced]);

    return DB::transaction(fn () => app(Part1RunQueue::class)->queue($run->berthingRequest, Part1RunReason::CustomsApproval, null));
}

function loseTheQueue(): void
{
    Redis::connection('ai')->del('queue:part1');
}

it('sends a lost job once, with a new job id', function () {
    queuedPart1Run();
    $first = AiJobDispatch::query()->sole()->last_job_id;
    loseTheQueue();
    $this->travel(31)->seconds();

    $sent = app(QueuedRunResender::class)->resend();
    $again = app(QueuedRunResender::class)->resend();

    $dispatch = AiJobDispatch::query()->sole();

    expect([$sent, $again])->toBe([1, 0])
        ->and(Redis::connection('ai')->llen('queue:part1'))->toBe(1)
        ->and($dispatch->send_count)->toBe(2)
        ->and($dispatch->last_job_id)->not->toBe($first);
});

it('sends a job that never reached Redis, only after the threshold', function () {
    $run = Part1Run::factory()->create();
    AiJobDispatch::factory()->create([
        'run_id' => $run->id,
        'payload' => ['berthing_request_id' => $run->berthing_request_id, 'reason' => 'CUSTOMS_APPROVAL'],
    ]);

    expect(app(QueuedRunResender::class)->resend())->toBe(0);

    $this->travel(31)->seconds();

    expect(app(QueuedRunResender::class)->resend())->toBe(1);
});

it('does not send again while the job is young or still in the queue', function () {
    queuedPart1Run();

    loseTheQueue();
    $this->travel(29)->seconds();
    expect(app(QueuedRunResender::class)->resend())->toBe(0);

    $dispatch = AiJobDispatch::query()->sole();
    Redis::connection('ai')->rpush('queue:part1', $dispatch->last_envelope);
    $this->travel(10)->minutes();

    expect(app(QueuedRunResender::class)->resend())->toBe(0)
        ->and(Redis::connection('ai')->llen('queue:part1'))->toBe(1);
});

it('sends nothing when another sweep takes the dispatch first', function () {
    $fake = AiJobPublisher::fake();
    $run = Part1Run::factory()->create();
    $dispatch = AiJobDispatch::factory()->create([
        'run_id' => $run->id,
        'payload' => ['berthing_request_id' => $run->berthing_request_id, 'reason' => 'CUSTOMS_APPROVAL'],
        'last_envelope' => '{"lost":true}',
        'last_sent_at' => now()->subSeconds(31),
        'send_count' => 1,
    ]);

    // Between this sweep's candidate query and its claim, another sweep claims the same dispatch.
    $redis = Mockery::mock();
    $redis->shouldReceive('lpos')->once()->andReturnUsing(function () use ($dispatch): bool {
        DB::table('ai_job_dispatches')->where('id', $dispatch->id)->update(['last_sent_at' => now()]);

        return false;
    });
    Redis::shouldReceive('connection')->with('ai')->andReturn($redis);

    expect(app(QueuedRunResender::class)->resend())->toBe(0)
        ->and($dispatch->fresh()->send_count)->toBe(1);
    $fake->assertNothingPublished();
});

it('does not send again for a run that is no longer QUEUED, or an abandoned dispatch', function (RunStatus $status) {
    $run = queuedPart1Run();
    loseTheQueue();
    DB::table('part1_runs')->where('id', $run->id)->update(['status' => $status->value]);
    $this->travel(31)->seconds();

    expect(app(QueuedRunResender::class)->resend())->toBe(0);

    DB::table('part1_runs')->where('id', $run->id)->update(['status' => 'QUEUED']);
    AiJobDispatch::query()->update(['abandoned_at' => now()]);

    expect(app(QueuedRunResender::class)->resend())->toBe(0);
})->with([RunStatus::Running, RunStatus::Done, RunStatus::Failed, RunStatus::Replaced]);

it('fails stale RUNNING runs of every run table, with an audit row, and leaves the result unhandled', function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    $old = ['status' => 'RUNNING', 'started_at' => now()->subSeconds(1801)];
    $runs = [
        RunJobType::Part1Run->value => Part1Run::factory()->create($old),
        RunJobType::Part2Solve->value => SolverRun::factory()->create($old),
        RunJobType::YardPlacement->value => YardRun::factory()->create($old + ['terminal_recommendation_id' => 1]),
        RunJobType::BaplieParse->value => BaplieParseRun::factory()->create($old + ['baplie_file_id' => 1]),
    ];
    $young = Part1Run::factory()->create(['status' => 'RUNNING', 'started_at' => now()->subSeconds(1700)]);
    $audits = AuditLog::query()->count();

    expect(app(StaleRunSweeper::class)->sweep())->toBe(4);

    foreach ($runs as $type => $run) {
        $row = DB::table(RunJobType::from($type)->runTable())->where('id', $run->id)->first();

        expect($row->status)->toBe($type === 'PART2_SOLVE' ? 'ERROR' : 'FAILED')
            ->and($row->finished_at)->not->toBeNull()
            ->and($row->result_handled_at)->toBeNull();
    }

    expect($young->fresh()->status)->toBe(RunStatus::Running)
        ->and(AuditLog::query()->count())->toBe($audits + 4)
        // A worker that finishes afterwards matches no RUNNING row (CT-08 §6 step 6).
        ->and(DB::table('part1_runs')->where('id', $runs['PART1_RUN']->id)->where('status', 'RUNNING')->update(['status' => 'DONE']))->toBe(0);
});

it('takes the stale limit from the port setting when it exists', function () {
    PortSetting::query()->updateOrCreate(['setting_key' => 'run_stale_after_seconds'], ['setting_value' => '60', 'value_type' => 'INT']);
    $run = Part1Run::factory()->create(['status' => 'RUNNING', 'started_at' => now()->subSeconds(61)]);

    expect(app(StaleRunSweeper::class)->sweep())->toBe(1)
        ->and($run->fresh()->status)->toBe(RunStatus::Failed);
});

it('ignores a stale limit below 60 seconds and uses the fallback', function () {
    Log::spy();
    PortSetting::query()->updateOrCreate(['setting_key' => 'run_stale_after_seconds'], ['setting_value' => '0', 'value_type' => 'INT']);
    $run = Part1Run::factory()->create(['status' => 'RUNNING', 'started_at' => now()->subMinutes(5)]);

    expect(app(StaleRunSweeper::class)->sweep())->toBe(0)
        ->and($run->fresh()->status)->toBe(RunStatus::Running);
    Log::shouldHaveReceived('warning')->once();
});

it('runs as ai:sweep-runs, scheduled every thirty seconds without overlapping', function () {
    $this->artisan('ai:sweep-runs')->expectsOutputToContain('Stale runs failed: 0. Jobs sent again: 0.')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'ai:sweep-runs'));

    expect($event)->not->toBeNull()
        ->and($event->repeatSeconds)->toBe(30)
        ->and($event->withoutOverlapping)->toBeTrue();
});
