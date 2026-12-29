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
use App\Modules\MasterData\Models\PilotProfile;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\Tugboat;
use App\Modules\MasterData\Models\TugMasterProfile;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Services\SolverRunQueue;
use Database\Seeders\AiSeedSpecSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/*
 * P3-I6: the Part 2 mock (`queue:part2`, CT-19 §3, CT-10): recommendations with their options, tugs, pilot and
 * rationale, and the `result_detail` of the run.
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
    test()->seed(AiSeedSpecSeeder::class);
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
        ->and(DB::table('recommendation_options')->where('option_rank', 1)->count())->toBe(2)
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

/**
 * A tug with its master, and a pilot, on a shift that covers the whole of 2027-03-10.
 */
function part2Shift(): PortShift
{
    return PortShift::query()->firstWhere('code', 'ALLDAY')
        ?? PortShift::factory()->create(['code' => 'ALLDAY', 'start_time' => '00:00:00', 'end_time' => '23:59:00']);
}

function part2Tug(float $pull = 55, string $status = 'AVAILABLE', bool $onShift = true): int
{
    $tug = Tugboat::factory()->create(['tug_power' => $pull, 'status' => $status]);
    $master = makeUserWithRole(Role::TugMaster);
    TugMasterProfile::factory()->create(['user_id' => $master->id, 'assigned_tugboat_id' => $tug->id]);

    if ($onShift) {
        DB::table('tug_master_schedules')->insert(['tug_master_user_id' => $master->id, 'shift_date' => '2027-03-10', 'port_shift_id' => part2Shift()->id, 'created_by' => test()->staff->id]);
    }

    return $tug->id;
}

function part2Pilot(bool $onShift = true): int
{
    $pilot = makeUserWithRole(Role::MarinePilot);
    PilotProfile::factory()->create(['user_id' => $pilot->id]);

    if ($onShift) {
        DB::table('pilot_schedules')->insert(['pilot_user_id' => $pilot->id, 'shift_date' => '2027-03-10', 'port_shift_id' => part2Shift()->id, 'created_by' => test()->staff->id]);
    }

    return $pilot->id;
}

function part2Options(int $requestId): Collection
{
    return DB::table('recommendation_options as o')->join('recommendations as r', 'r.id', '=', 'o.recommendation_id')
        ->where('r.berthing_request_id', $requestId)->orderBy('o.option_rank')->get(['o.*', 'r.source', 'r.purpose', 'r.status']);
}

function part2TugIds(int $optionId): array
{
    return DB::table('recommendation_option_tugs')->where('option_id', $optionId)->orderBy('tugboat_id')->pluck('tugboat_id')->all();
}

function part2TemplateCode(object $option): string
{
    return DB::table('rationale_templates')->where('id', $option->rationale_template_id)->value('code');
}

function part2Vessel(BerthingRequest $request, float $loa): BerthingRequest
{
    DB::table('vessels')->where('id', $request->vessel_id)->update(['loa' => $loa]);

    return $request;
}

it('writes three ranked options an hour apart, with tugs, a pilot, a rationale and factors', function () {
    $tugs = [part2Tug(), part2Tug(), part2Tug()];
    $pilot = part2Pilot();
    $request = part2Vessel(part2Request(), 200);

    playPart2([$request]);

    $options = part2Options($request->id);
    $best = $options[0];

    expect($options->pluck('option_rank')->all())->toBe([1, 2, 3])
        ->and($options->pluck('planned_start')->all())->toBe(['2027-03-10 08:00:00', '2027-03-10 09:00:00', '2027-03-10 10:00:00'])
        ->and($options->pluck('pilot_user_id')->unique()->all())->toBe([$pilot])
        ->and($best->pilot_end)->toBe('2027-03-10 10:00:00')
        ->and(part2TugIds($best->id))->toBe([$tugs[0], $tugs[1]])
        ->and(part2TugIds($options[2]->id))->toBe($tugs)
        ->and($options->map(fn (object $option): string => part2TemplateCode($option))->all())->toBe(['BERTH_BEST_NO_WAIT', 'BERTH_ALT_WAIT', 'BERTH_ALT_RESOURCES'])
        ->and(json_decode($best->rationale_params, true))->toBe(['etb' => '2027-03-10T08:00:00Z', 'berth' => $this->berth->code, 'vessel' => 'MSC Aurora'])
        ->and(json_decode($options[2]->rationale_params, true))->toMatchArray(['tug_count' => 3, 'waiting_minutes' => 120]);

    $factors = DB::table('recommendation_rationale_factors as f')->join('objective_terms as t', 't.id', '=', 'f.objective_term_id')
        ->where('f.option_id', $options[2]->id)->orderBy('f.display_order')->get(['t.code', 'f.factor_value']);

    expect($factors->pluck('code')->all())->toBe(['WAITING_TIME', 'RESOURCE_COST'])
        ->and((float) $options[2]->objective_score)->toBe((float) $factors->sum('factor_value'));
});

it('writes as many options as the port setting asks for', function () {
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_options_per_request'], ['setting_value' => '1', 'value_type' => 'INT']);
    $request = part2Request();

    [$runId] = playPart2([$request]);

    expect(part2Options($request->id))->toHaveCount(1)
        ->and(json_decode(solverRunRow($runId)->result_detail, true)['requests'][0]['options_count'])->toBe(1);
});

it('gives a FIFO plan one option, explained by BERTH_FIFO with no factors', function () {
    $request = part2Request('MSC Aurora [MOCK:FIFO_FALLBACK]');

    playPart2([$request]);

    $options = part2Options($request->id);

    expect($options)->toHaveCount(1)
        ->and(part2TemplateCode($options[0]))->toBe('BERTH_FIFO')
        ->and($options[0]->objective_score)->toBeNull()
        ->and(DB::table('recommendation_rationale_factors')->count())->toBe(0);
});

it('uses only tugs and pilots that are on shift, in service and strong enough', function () {
    part2Tug(status: 'MAINTENANCE');
    part2Tug(onShift: false);
    part2Tug(pull: 5);
    part2Pilot(onShift: false);
    $usable = part2Tug();
    $request = part2Vessel(part2Request(), 200);

    playPart2([$request]);

    $best = part2Options($request->id)[0];

    expect(part2TugIds($best->id))->toBe([$usable])
        ->and($best->pilot_user_id)->toBeNull()
        ->and($best->pilot_start)->toBeNull();
});

it('does not give two requests of one solve, or of a later one, the same tug or pilot at the same time', function () {
    part2Tug();
    part2Pilot();
    $first = part2Request();
    $second = part2Request('Nile Trader');

    playPart2([$first, $second]);
    $third = part2Request('Delta Hope');
    playPart2([$third]);

    expect(part2TugIds(part2Options($first->id)[0]->id))->toHaveCount(1)
        ->and(part2Options($first->id)[0]->pilot_user_id)->not->toBeNull()
        ->and(part2TugIds(part2Options($second->id)[0]->id))->toBe([])
        ->and(part2Options($second->id)[0]->pilot_user_id)->toBeNull()
        ->and(part2TugIds(part2Options($third->id)[0]->id))->toBe([])
        ->and(part2Options($third->id)[0]->pilot_user_id)->toBeNull();
});

it('prefers a berth that no pending recommendation holds at that time', function () {
    $free = Berth::factory()->create(['status' => 'ACTIVE']);
    DB::table('berth_terminals')->insert(['berth_id' => $free->id, 'terminal_id' => $this->terminal->id]);
    $first = part2Request();
    playPart2([$first]);
    $second = part2Request('Nile Trader');

    playPart2([$second]);

    expect(part2Options($second->id)[0]->berth_id)->not->toBe(part2Options($first->id)[0]->berth_id);
});

it('keeps a tug of a confirmed plan out, and writes a delay re-plan next to that plan', function () {
    $held = part2Tug();
    $free = part2Tug();
    $request = part2Request();
    playPart2([$request]);
    $option = part2Options($request->id)[0];
    DB::table('recommendations')->where('id', $option->recommendation_id)->update(['status' => 'CONFIRMED']);
    $plan = OperationalPlan::factory()->create(['berthing_request_id' => $request->id, 'recommendation_id' => $option->recommendation_id, 'recommendation_option_id' => $option->id]);
    PlanComponent::factory()->create(['operational_plan_id' => $plan->id, 'component_type' => 'TUG', 'berth_id' => null, 'tugboat_id' => $held, 'planned_start' => '2027-03-10 07:00:00', 'planned_end' => '2027-03-10 14:00:00']);

    $other = part2Request('Nile Trader');
    playPart2([$other]);
    expect(part2TugIds(part2Options($other->id)[0]->id))->toBe([$free]);

    $run = DB::transaction(fn () => app(SolverRunQueue::class)->queue([Part2Trigger::replan($request->id, $plan->id)], now(), now()->addDays(3)));
    app(MockWorker::class)->process('queue:part2', json_encode(collect(app(AiJobPublisher::class)->published(AiJobType::Part2Solve))->last()));

    $replan = part2Options($request->id)->where('purpose', 'DELAY_REPLAN')->values();

    expect(solverRunRow($run->id)->status)->toBe('OPTIMAL')
        ->and(part2VersionStatuses($request))->toBe(['CONFIRMED', 'PENDING_REVIEW'])
        ->and($replan)->not->toBeEmpty()
        ->and(part2TemplateCode($replan[0]))->toBe('BERTH_REPLAN');
});

/**
 * The statuses of a request's versions, oldest first.
 *
 * @return list<string>
 */
function part2VersionStatuses(BerthingRequest $request): array
{
    return DB::table('recommendations')->where('berthing_request_id', $request->id)->orderBy('id')->pluck('status')->all();
}

it('replaces the current version of a request that is solved again', function (string $previousStatus) {
    $request = part2Request();
    playPart2([$request]);
    DB::table('recommendations')->update(['status' => $previousStatus]);

    [$runId] = playPart2([$request]);

    expect(solverRunRow($runId)->status)->toBe('OPTIMAL')
        ->and(part2VersionStatuses($request))->toBe(['REPLACED', 'PENDING_REVIEW'])
        ->and(DB::table('recommendations')->latest('id')->value('solver_run_id'))->toBe($runId);
})->with(['PENDING_REVIEW', 'MODIFIED_BY_STAFF']);

it('replaces the current version with a FIFO one too', function () {
    $request = part2Request();
    playPart2([$request]);
    DB::table('vessels')->where('id', $request->vessel_id)->update(['name' => 'MSC Aurora [MOCK:FIFO_FALLBACK]']);

    playPart2([$request]);

    expect(part2VersionStatuses($request))->toBe(['REPLACED', 'PENDING_REVIEW'])
        ->and(DB::table('recommendations')->latest('id')->value('source'))->toBe('FIFO');
});

it('keeps the current version when the new solve writes none for the request', function (string $scenario, string $outcome) {
    $request = part2Request();
    playPart2([$request]);
    DB::table('vessels')->where('id', $request->vessel_id)->update(['name' => "MSC Aurora [MOCK:{$scenario}]"]);

    playPart2([$request]);

    expect($this->completions->sent()[1]['outcome'])->toBe($outcome)
        ->and(part2VersionStatuses($request))->toBe(['PENDING_REVIEW']);
})->with([
    'no plan' => ['NO_FEASIBLE_PLAN', 'NO_FEASIBLE_PLAN'],
    'failure' => ['GENERATION_FAILED', 'GENERATION_FAILED'],
]);

it('replaces only the solved request of a PARTIALLY_SOLVED solve', function () {
    $solved = part2Request('MSC Aurora [MOCK:PARTIALLY_SOLVED]');
    $unsolved = part2Request('Nile Trader');
    playPart2([$solved]);
    playPart2([$unsolved]);

    playPart2([$solved, $unsolved]);

    expect($this->completions->sent()[2]['outcome'])->toBe('PARTIALLY_SOLVED')
        ->and(part2VersionStatuses($solved))->toBe(['REPLACED', 'PENDING_REVIEW'])
        ->and(part2VersionStatuses($unsolved))->toBe(['PENDING_REVIEW']);
});

it('rolls the whole solve back with PRECONDITION_FAILED when one version is confirmed', function () {
    $pending = part2Request();
    $confirmed = part2Request('Nile Trader');
    playPart2([$pending, $confirmed]);
    DB::table('recommendations')->where('berthing_request_id', $confirmed->id)->update(['status' => 'CONFIRMED']);

    // The pending request is first, so its version is already replaced and its new one written when the solve fails.
    [$runId, $result] = playPart2([$pending, $confirmed]);

    $detail = json_decode(solverRunRow($runId)->result_detail, true);

    expect($result)->toBe(MockWorkResult::Sent)
        ->and(solverRunRow($runId)->status)->toBe('ERROR')
        ->and($detail)->toMatchArray(['outcome' => 'GENERATION_FAILED', 'requests' => []])
        ->and($detail['failure_reason']['error_category'])->toBe('PRECONDITION_FAILED')
        ->and($this->completions->sent()[1])->toMatchArray(['status' => 'FAILED', 'outcome' => 'GENERATION_FAILED', 'error_category' => 'PRECONDITION_FAILED'])
        ->and(part2VersionStatuses($pending))->toBe(['PENDING_REVIEW'])
        ->and(part2VersionStatuses($confirmed))->toBe(['CONFIRMED'])
        ->and(DB::table('recommendation_options')->join('recommendations as r', 'r.id', '=', 'recommendation_id')->where('r.solver_run_id', $runId)->count())->toBe(0);
});

it('fails with CONFIGURATION_ERROR when a rationale template is not seeded', function () {
    DB::table('rationale_templates')->where('code', 'BERTH_BEST_WAIT')->update(['is_active' => false]);

    playPart2([part2Request()]);

    expect($this->completions->sent()[0])->toMatchArray(['status' => 'FAILED', 'error_category' => 'CONFIGURATION_ERROR'])
        ->and(DB::table('recommendations')->count())->toBe(0);
});

it('keeps the pilot of a confirmed plan out', function () {
    $held = part2Pilot();
    $request = part2Request();
    playPart2([$request]);
    $option = part2Options($request->id)[0];
    DB::table('recommendations')->where('id', $option->recommendation_id)->update(['status' => 'CONFIRMED']);
    $plan = OperationalPlan::factory()->create(['berthing_request_id' => $request->id, 'recommendation_id' => $option->recommendation_id, 'recommendation_option_id' => $option->id]);
    PlanComponent::factory()->create([
        'operational_plan_id' => $plan->id, 'component_type' => 'PILOT', 'berth_id' => null,
        'assigned_user_id' => $held, 'assigned_by' => $this->staff->id, 'assigned_at' => now(),
        'planned_start' => '2027-03-10 07:00:00', 'planned_end' => '2027-03-10 14:00:00',
    ]);

    $other = part2Request('Nile Trader');
    [$runId] = playPart2([$other]);

    expect(solverRunRow($runId)->status)->toBe('OPTIMAL')
        ->and(part2Options($other->id)[0]->pilot_user_id)->toBeNull();
});
