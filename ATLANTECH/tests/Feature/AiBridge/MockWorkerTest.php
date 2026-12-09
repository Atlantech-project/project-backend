<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\AiBridge\Mock\CompletionSender;
use App\Modules\AiBridge\Mock\MockConnection;
use App\Modules\AiBridge\Mock\MockJob;
use App\Modules\AiBridge\Mock\MockOutcome;
use App\Modules\AiBridge\Mock\MockWorker;
use App\Modules\AiBridge\Mock\MockWorkResult;
use App\Modules\AiBridge\Mock\ScenarioResolver;
use App\Modules\AiBridge\Mock\Writers\Part1Writer;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Publishing\EnvelopeValidator;
use App\Modules\AiBridge\Testing\FakeAiJobPublisher;
use App\Modules\AiBridge\Testing\FakeCompletionSender;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Environment\Models\TideConstituentSet;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Recommendation\Services\Part1RunQueue;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;

/*
 * P3-I6: the mock workers follow the worker rules of CT-08 §6 (claim, guarded final update, C-06 after the commit) and
 * the scenarios of CT-19 §3. Part 1 is the writer used to test the common steps; the other queues have their own files.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->publisher = AiJobPublisher::fake();
    $this->completions = CompletionSender::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
    TideConstituentSet::factory()->create(['is_active' => true]);
    DB::table('constraint_types')->insert(['code' => 'MAX_WIND_KN', 'category' => 'ENVIRONMENTAL', 'unit' => 'KNOTS', 'comparator' => 'MAX_ALLOWED']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A QUEUED Part 1 run and the message the Backend published for it.
 *
 * @return array{0: BerthingRequest, 1: int, 2: array<string, mixed>}
 */
function mockQueuedPart1Run(string $vesselName = 'MSC Aurora', array $payload = []): array
{
    $request = BerthingRequest::factory()->create([
        'status' => S::CustomsApproved,
        'vessel_id' => Vessel::factory()->create(['name' => $vesselName])->id,
        'requested_eta' => '2027-03-10 08:30:00',
    ])->refresh();

    $run = DB::transaction(fn () => app(Part1RunQueue::class)->queue($request, Part1RunReason::CustomsApproval, null));
    /** @var FakeAiJobPublisher $publisher */
    $publisher = app(AiJobPublisher::class);
    $message = collect($publisher->published(AiJobType::Part1Run))->last(fn (array $m): bool => $m['run_id'] === $run->id);

    return [$request, $run->id, [...$message, 'payload' => [...$message['payload'], ...$payload]]];
}

function mockPlayPart1(array $message): MockWorkResult
{
    return app(MockWorker::class)->process('queue:part1', json_encode($message));
}

function mockPart1RunRow(int $id): object
{
    return DB::table('part1_runs')->where('id', $id)->first();
}

it('claims a queued run, writes its result and sends one C-06 that matches the schema', function () {
    [$request, $runId, $message] = mockQueuedPart1Run();

    expect(mockPlayPart1($message))->toBe(MockWorkResult::Sent);

    $run = mockPart1RunRow($runId);
    $sent = $this->completions->sent();

    expect($run->status)->toBe('DONE')
        ->and($run->outcome)->toBe('WINDOWS_FOUND')
        ->and($run->started_at)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->result_handled_at)->toBeNull()
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->toMatchArray([
            'job_type' => 'PART1_RUN',
            'job_id' => $message['job_id'],
            'run_id' => $runId,
            'status' => 'DONE',
            'outcome' => 'WINDOWS_FOUND',
            'error_category' => null,
            'entry_window_proposal_id' => $run->entry_window_proposal_id,
            'worker_version' => CompletionSender::WORKER_VERSION,
        ]);
});

it('ignores a delivery of a run that is no longer queued and sends nothing', function (string $status) {
    [, $runId, $message] = mockQueuedPart1Run();
    DB::table('part1_runs')->where('id', $runId)->update(['status' => $status]);

    expect(mockPlayPart1($message))->toBe(MockWorkResult::Ignored);

    $this->completions->assertNothingSent();
    expect(mockPart1RunRow($runId)->status)->toBe($status)
        ->and(DB::table('entry_window_proposals')->count())->toBe(0);
})->with(['REPLACED', 'RUNNING', 'DONE', 'FAILED']);

it('handles a duplicate delivery once', function () {
    [, , $message] = mockQueuedPart1Run();

    expect(mockPlayPart1($message))->toBe(MockWorkResult::Sent)
        ->and(mockPlayPart1($message))->toBe(MockWorkResult::Ignored)
        ->and($this->completions->sent())->toHaveCount(1)
        ->and(DB::table('entry_window_proposals')->count())->toBe(1);
});

it('rolls everything back and sends nothing when the run stopped being RUNNING while it worked', function () {
    [, , $message] = mockQueuedPart1Run();

    $sweeper = new class(app(MockConnection::class)) extends Part1Writer
    {
        public function write(MockJob $job, string $scenario): ?MockOutcome
        {
            // The sweeper marks the run FAILED between the claim and the final update.
            DB::table('part1_runs')->where('id', $job->runId)->update(['status' => 'FAILED', 'outcome' => null]);

            return parent::write($job, $scenario);
        }
    };

    $worker = new MockWorker(
        app(EnvelopeValidator::class),
        app(ScenarioResolver::class),
        $this->completions,
        app(MockConnection::class),
        [$sweeper],
    );

    expect($worker->process('queue:part1', json_encode($message)))->toBe(MockWorkResult::Abandoned);

    $this->completions->assertNothingSent();
    // The sweeper's change above is inside the same test connection, so it is rolled back too; its row is not the point.
    expect(DB::table('entry_window_proposals')->count())->toBe(0)
        ->and(DB::table('forecast_runs')->count())->toBe(0)
        ->and(DB::table('feasible_windows')->count())->toBe(0);
});

it('finishes the run FAILED / INVALID_ENVELOPE when the message is invalid but the run can be read', function () {
    [, $runId, $message] = mockQueuedPart1Run();
    unset($message['payload']['reason']);

    expect(mockPlayPart1($message))->toBe(MockWorkResult::Sent);

    expect(mockPart1RunRow($runId)->status)->toBe('FAILED')
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'FAILED', 'outcome' => null, 'error_category' => 'INVALID_ENVELOPE', 'run_id' => $runId]);
});

it('answers FAILED / INVALID_ENVELOPE when the job type does not match the queue', function () {
    [, $runId, $message] = mockQueuedPart1Run();

    expect(app(MockWorker::class)->process('queue:part1', json_encode([...$message, 'job_type' => 'PART2_SOLVE'])))->toBe(MockWorkResult::Sent)
        ->and($this->completions->sent()[0]['error_category'])->toBe('INVALID_ENVELOPE')
        ->and(mockPart1RunRow($runId)->status)->toBe('FAILED');
});

it('logs and drops a message it cannot identify', function (string $raw) {
    expect(app(MockWorker::class)->process('queue:part1', $raw))->toBe(MockWorkResult::Dropped);

    $this->completions->assertNothingSent();
})->with([
    'not JSON' => ['{nope'],
    'no run id' => [fn () => json_encode(['job_type' => 'PART1_RUN', 'job_id' => '6c1f9c5e-3f0b-4c7a-9b8e-2a5d1c0f7e11', 'run_id' => null])],
    'no job id' => [fn () => json_encode(['job_type' => 'PART1_RUN', 'run_id' => 5])],
]);

it('drops a message for a queue it does not serve', function () {
    expect(app(MockWorker::class)->process('queue:other', '{}'))->toBe(MockWorkResult::Dropped);
});

it('finishes the run FAILED / INTERNAL_ERROR and rolls back its rows when the writer throws', function () {
    [, $runId, $message] = mockQueuedPart1Run();
    DB::table('tide_constituent_sets')->delete();

    expect(mockPlayPart1($message))->toBe(MockWorkResult::Sent);

    expect(mockPart1RunRow($runId)->status)->toBe('FAILED')
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'FAILED', 'error_category' => 'INTERNAL_ERROR', 'entry_window_proposal_id' => null])
        ->and(DB::table('forecast_runs')->count())->toBe(0);
});

it('writes no audit row, status history or request transition', function () {
    [$request, , $message] = mockQueuedPart1Run();
    $audits = AuditLog::query()->count();
    $histories = DB::table('berthing_request_status_histories')->count();

    mockPlayPart1($message);

    expect(AuditLog::query()->count())->toBe($audits)
        ->and(DB::table('berthing_request_status_histories')->count())->toBe($histories)
        ->and($request->fresh()->status)->toBe(S::CustomsApproved);
});

it('refuses to start the command in production', function () {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('ai:mock-worker', ['--once' => true])->assertFailed();
});

it('refuses an unknown queue', function () {
    $this->artisan('ai:mock-worker', ['--queue' => ['queue:nope'], '--once' => true])->assertFailed();
});

it('keeps the fake sender in the container for the tests above', function () {
    expect(app(CompletionSender::class))->toBeInstanceOf(FakeCompletionSender::class);
});

it('plays WINDOWS_FOUND with a proposal, windows after the requested arrival and a blocked period', function () {
    [$request, $runId, $message] = mockQueuedPart1Run();

    mockPlayPart1($message);

    $proposal = DB::table('entry_window_proposals')->sole();
    $windows = DB::table('feasible_windows')->where('proposal_id', $proposal->id)->orderBy('window_start')->get();

    expect($proposal->berthing_request_id)->toBe($request->id)
        ->and($proposal->status)->toBe('PROPOSED')
        ->and(mockPart1RunRow($runId)->entry_window_proposal_id)->toBe($proposal->id)
        ->and($windows)->toHaveCount(3)
        ->and($windows[0]->window_start)->toBe('2027-03-10 08:00:00')
        ->and(DB::table('blocked_periods')->where('proposal_id', $proposal->id)->count())->toBe(1)
        ->and(DB::table('forecast_runs')->sole()->berthing_request_id)->toBe($request->id)
        ->and(DB::table('tide_prediction_runs')->count())->toBe(1);
});

it('gives the same windows for the same request every time', function () {
    [, , $first] = mockQueuedPart1Run();
    [, , $second] = mockQueuedPart1Run();

    mockPlayPart1($first);
    mockPlayPart1($second);

    $starts = DB::table('feasible_windows')->orderBy('id')->pluck('window_start')->all();

    expect(array_slice($starts, 0, 3))->toBe(array_slice($starts, 3, 3));
});

it('plays NO_FEASIBLE_WINDOW with an empty proposal and the blocked periods linked from the run (DEC-07)', function () {
    [, $runId, $message] = mockQueuedPart1Run('MSC Aurora [MOCK:NO_FEASIBLE_WINDOW]');

    mockPlayPart1($message);

    $proposal = DB::table('entry_window_proposals')->sole();

    expect(mockPart1RunRow($runId))->toMatchArray(['status' => 'DONE', 'outcome' => 'NO_FEASIBLE_WINDOW', 'entry_window_proposal_id' => $proposal->id])
        ->and(DB::table('feasible_windows')->count())->toBe(0)
        ->and(DB::table('blocked_periods')->where('proposal_id', $proposal->id)->count())->toBe(1)
        ->and($this->completions->sent()[0])->toMatchArray(['outcome' => 'NO_FEASIBLE_WINDOW', 'entry_window_proposal_id' => $proposal->id]);
});

it('plays ENV_DATA_UNAVAILABLE with a run and no proposal', function () {
    [, $runId, $message] = mockQueuedPart1Run('MSC Aurora [MOCK:ENV_DATA_UNAVAILABLE]');

    mockPlayPart1($message);

    expect(mockPart1RunRow($runId))->toMatchArray(['status' => 'DONE', 'outcome' => 'ENV_DATA_UNAVAILABLE', 'entry_window_proposal_id' => null])
        ->and(DB::table('entry_window_proposals')->count())->toBe(0)
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'DONE', 'outcome' => 'ENV_DATA_UNAVAILABLE', 'entry_window_proposal_id' => null]);
});

it('plays FAILED as a failed run with INTERNAL_ERROR', function () {
    [, $runId, $message] = mockQueuedPart1Run('MSC Aurora [MOCK:FAILED]');

    mockPlayPart1($message);

    expect(mockPart1RunRow($runId))->toMatchArray(['status' => 'FAILED', 'outcome' => null])
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'FAILED', 'outcome' => null, 'error_category' => 'INTERNAL_ERROR']);
});

it('uses the manual forecast run of a MANUAL_DATA job instead of making one', function () {
    [$request, , $message] = mockQueuedPart1Run();
    $manual = DB::table('forecast_runs')->insertGetId([
        'source' => 'MANUAL', 'pull_type' => 'MANUAL', 'provider_rank' => 'MANUAL', 'berthing_request_id' => $request->id,
        'submitted_by' => $this->staff->id, 'status' => 'SUCCESS', 'pulled_at' => now(),
        'wind_speed_unit' => 'KNOTS', 'current_speed_unit' => 'KNOTS', 'visibility_unit' => 'NAUTICAL_MILES',
    ]);
    $message['payload'] = [...$message['payload'], 'reason' => 'MANUAL_DATA', 'manual_forecast_run_id' => $manual];

    mockPlayPart1($message);

    expect(DB::table('forecast_runs')->count())->toBe(1)
        ->and(DB::table('entry_window_proposals')->sole()->forecast_run_id)->toBe($manual);
});
