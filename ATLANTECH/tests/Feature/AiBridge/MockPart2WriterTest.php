<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Mock\CompletionSender;
use App\Modules\AiBridge\Mock\MockWorker;
use App\Modules\AiBridge\Mock\MockWorkResult;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Testing\FakeAiJobPublisher;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Services\SolverRunQueue;
use Illuminate\Support\Facades\DB;

/*
 * P3-I6: the Part 2 mock (`queue:part2`, CT-19 §3, CT-10): recommendations, one option per solved request and the
 * `result_detail` of the run.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->publisher = AiJobPublisher::fake();
    $this->completions = CompletionSender::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->terminal = Terminal::factory()->create();
    $berth = Berth::factory()->create(['status' => 'ACTIVE']);
    DB::table('berth_terminals')->insert(['berth_id' => $berth->id, 'terminal_id' => $this->terminal->id]);
    $this->berth = $berth;
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A request whose entry window is CONFIRMED (the input of Part 2), unless `$confirmed` is false.
 */
function part2Request(string $vesselName = 'MSC Aurora', bool $confirmed = true): BerthingRequest
{
    $request = BerthingRequest::factory()->create([
        'status' => S::EntryWindowConfirmed,
        'requested_terminal_id' => test()->terminal->id,
        'vessel_id' => Vessel::factory()->create(['name' => $vesselName])->id,
    ])->refresh();

    if ($confirmed) {
        $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id]);
        $window = FeasibleWindow::factory()->create(['proposal_id' => $proposal->id, 'window_start' => '2027-03-10 08:00:00', 'window_end' => '2027-03-10 12:00:00']);
        DB::table('entry_window_proposals')->where('id', $proposal->id)->update([
            'status' => 'CONFIRMED', 'confirmed_window_id' => $window->id, 'confirmed_by' => test()->staff->id, 'confirmed_at' => now(),
        ]);
    }

    return $request;
}

/**
 * Queues one solve for the requests and plays it.
 *
 * @param  list<BerthingRequest>  $requests
 * @return array{0: int, 1: MockWorkResult}
 */
function playPart2(array $requests): array
{
    $ids = array_map(fn (BerthingRequest $request): int => $request->id, $requests);
    $run = DB::transaction(fn () => app(SolverRunQueue::class)->queue([Part2Trigger::newRequest($ids)], now(), now()->addDays(3)));
    /** @var FakeAiJobPublisher $publisher */
    $publisher = app(AiJobPublisher::class);
    $message = collect($publisher->published(AiJobType::Part2Solve))->last();

    return [$run->id, app(MockWorker::class)->process('queue:part2', json_encode($message))];
}

function solverRunRow(int $id): object
{
    return DB::table('solver_runs')->where('id', $id)->first();
}

it('plays SOLVED with a recommendation and an option for every request', function () {
    $first = part2Request();
    $second = part2Request('Nile Trader');

    [$runId, $result] = playPart2([$first, $second]);

    $run = solverRunRow($runId);
    $detail = json_decode($run->result_detail, true);

    expect($result)->toBe(MockWorkResult::Sent)
        ->and($run->status)->toBe('OPTIMAL')
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->solver_version)->toBe('cp-sat-9')
        ->and(DB::table('recommendations')->where('solver_run_id', $runId)->count())->toBe(2)
        ->and(DB::table('recommendation_options')->count())->toBe(2)
        ->and(DB::table('recommendation_options')->value('berth_id'))->toBe($this->berth->id)
        ->and(DB::table('recommendation_options')->value('planned_start'))->toBe('2027-03-10 08:00:00')
        ->and($detail['outcome'])->toBe('SOLVED')
        ->and(array_column($detail['requests'], 'outcome'))->toBe(['SOLVED', 'SOLVED'])
        ->and($this->completions->sent()[0])->toMatchArray(['job_type' => 'PART2_SOLVE', 'run_id' => $runId, 'status' => 'DONE', 'outcome' => 'SOLVED', 'error_category' => null]);
});

it('plays PARTIALLY_SOLVED: the first request is solved and the others carry binding constraints', function () {
    $first = part2Request('MSC Aurora [MOCK:PARTIALLY_SOLVED]');
    $second = part2Request();

    [$runId] = playPart2([$first, $second]);

    $detail = json_decode(solverRunRow($runId)->result_detail, true);

    expect(solverRunRow($runId)->status)->toBe('OPTIMAL')
        ->and($detail['outcome'])->toBe('PARTIALLY_SOLVED')
        ->and($detail['requests'][0]['outcome'])->toBe('SOLVED')
        ->and($detail['requests'][1])->toMatchArray(['outcome' => 'NO_FEASIBLE_PLAN', 'recommendation_id' => null, 'options_count' => 0])
        ->and($detail['requests'][1]['binding_constraints'][0]['kind'])->toBe('STRUCTURAL')
        ->and(DB::table('recommendations')->count())->toBe(1)
        ->and($this->completions->sent()[0]['outcome'])->toBe('PARTIALLY_SOLVED');
});

it('calls a PARTIALLY_SOLVED scenario with one request SOLVED, because nothing was left unsolved', function () {
    playPart2([part2Request('MSC Aurora [MOCK:PARTIALLY_SOLVED]')]);

    expect($this->completions->sent()[0]['outcome'])->toBe('SOLVED');
});

it('plays FIFO_FALLBACK with FIFO recommendations, an ERROR run and a TIMEOUT reason', function () {
    [$runId] = playPart2([part2Request('MSC Aurora [MOCK:FIFO_FALLBACK]')]);

    $detail = json_decode(solverRunRow($runId)->result_detail, true);

    expect(solverRunRow($runId)->status)->toBe('ERROR')
        ->and(DB::table('recommendations')->value('source'))->toBe('FIFO')
        ->and($detail['failure_reason']['error_category'])->toBe('TIMEOUT')
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'DONE', 'outcome' => 'FIFO_FALLBACK', 'error_category' => 'TIMEOUT']);
});

it('plays NO_FEASIBLE_PLAN with an INFEASIBLE run and no recommendations', function () {
    [$runId] = playPart2([part2Request('MSC Aurora [MOCK:NO_FEASIBLE_PLAN]')]);

    $detail = json_decode(solverRunRow($runId)->result_detail, true);

    expect(solverRunRow($runId)->status)->toBe('INFEASIBLE')
        ->and(DB::table('recommendations')->count())->toBe(0)
        ->and($detail['requests'][0]['binding_constraints'])->not->toBeEmpty()
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'DONE', 'outcome' => 'NO_FEASIBLE_PLAN']);
});

it('plays GENERATION_FAILED as FAILED with INTERNAL_ERROR and an ERROR run', function () {
    [$runId] = playPart2([part2Request('MSC Aurora [MOCK:GENERATION_FAILED]')]);

    expect(solverRunRow($runId)->status)->toBe('ERROR')
        ->and(json_decode(solverRunRow($runId)->result_detail, true)['failure_reason']['error_category'])->toBe('INTERNAL_ERROR')
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'FAILED', 'outcome' => 'GENERATION_FAILED', 'error_category' => 'INTERNAL_ERROR']);
});

it('cannot solve a request without a confirmed entry window, and says why', function () {
    [$runId] = playPart2([part2Request(confirmed: false)]);

    $detail = json_decode(solverRunRow($runId)->result_detail, true);

    expect($detail['outcome'])->toBe('NO_FEASIBLE_PLAN')
        ->and($detail['requests'][0]['binding_constraints'][0]['constraint_type_code'])->toBe('ENTRY_WINDOW')
        ->and(solverRunRow($runId)->status)->toBe('INFEASIBLE');
});

it('cannot solve a request when its terminal has no ACTIVE berth, and says why', function () {
    DB::table('berths')->where('id', $this->berth->id)->update(['status' => 'MAINTENANCE']);

    [$runId] = playPart2([part2Request()]);

    expect(json_decode(solverRunRow($runId)->result_detail, true)['requests'][0]['binding_constraints'][0]['constraint_type_code'])->toBe('BERTH_UNAVAILABLE');
});
