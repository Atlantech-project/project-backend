<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Completion\CompletionRouter;
use App\Modules\AiBridge\Completion\CompletionValidator;
use App\Modules\AiBridge\Completion\RoutingResult;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Mock\CompletionSender;
use App\Modules\AiBridge\Mock\MockWorker;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\SolverRunQueue;
use Database\Seeders\AiSeedSpecSeeder;
use Illuminate\Support\Facades\DB;

/*
 * P4-L1: from a confirmed entry window to a confirmed plan over the API, with the mock worker in the place of `w_part2`.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->publisher = AiJobPublisher::fake();
    $this->completions = CompletionSender::fake();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    usePortProfile();
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->terminal = Terminal::factory()->create();
    DB::table('berth_terminals')->insert(['berth_id' => Berth::factory()->create()->id, 'terminal_id' => $this->terminal->id]);
    $this->bulkCarrier = VesselType::factory()->create(['code' => 'BULK_CARRIER']);
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
    $this->seed(AiSeedSpecSeeder::class);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function requestWithWindow(): BerthingRequest
{
    $request = BerthingRequest::factory()->create([
        'status' => BerthingRequestStatus::EntryWindowConfirmed,
        'requested_terminal_id' => test()->terminal->id,
        'vessel_id' => Vessel::factory()->create(['loa' => 150, 'vessel_type_id' => test()->bulkCarrier->id])->id,
    ]);
    $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id]);
    $window = FeasibleWindow::factory()->create(['proposal_id' => $proposal->id, 'window_start' => '2027-03-10 08:00:00', 'window_end' => '2027-03-10 12:00:00']);
    DB::table('entry_window_proposals')->where('id', $proposal->id)->update([
        'status' => 'CONFIRMED', 'confirmed_window_id' => $window->id, 'confirmed_by' => test()->staff->id, 'confirmed_at' => now(),
    ]);

    return $request;
}

/**
 * One solve for the requests: queued, played by the mock and handled by the Backend.
 */
function solveFor(BerthingRequest ...$requests): SolverRun
{
    $run = DB::transaction(fn () => app(SolverRunQueue::class)->queue([Part2Trigger::newRequest(array_column($requests, 'id'))], now(), now()->addDays(3)));
    $job = collect(test()->publisher->published(AiJobType::Part2Solve))->last();
    app(MockWorker::class)->process('queue:part2', json_encode($job));
    $message = json_encode(collect(test()->completions->sent())->last());
    expect(app(CompletionRouter::class)->route(app(CompletionValidator::class)->parse($message)))->toBe(RoutingResult::Handled);

    return $run->refresh();
}

it('goes from a solve to a confirmed plan, and the next solve and a later solve respect it', function () {
    foreach (range(1, 6) as $ignored) {
        rosteredTug()->update(['tug_power' => 60]);
        rosteredPilot();
    }
    $request = requestWithWindow();
    solveFor($request);
    $path = "/api/v1/berthing-requests/{$request->id}/recommendation";
    $this->actingAs($this->staff, 'web');

    $shown = $this->getJson($path)->assertOk();
    $this->postJson("{$path}/confirm", ['version' => $shown->json('version'), 'recommendation_option_id' => $shown->json('options.0.id')])->assertOk();

    $plan = OperationalPlan::query()->sole();
    $bookedTugs = PlanComponent::query()->whereNotNull('tugboat_id')->pluck('tugboat_id')->all();
    expect($request->fresh()->status)->toBe(BerthingRequestStatus::PlanConfirmed)
        ->and($bookedTugs)->toEqualCanonicalizing(array_column($shown->json('options.0.tugs'), 'id'))
        ->and($bookedTugs)->not->toBeEmpty();

    // The solver sees the booking: the tugs and the pilot are not offered for the same time.
    $neighbour = requestWithWindow();
    solveFor($neighbour);
    $offered = $this->getJson("/api/v1/berthing-requests/{$neighbour->id}/recommendation")->assertOk();
    expect(array_intersect(array_column($offered->json('options.0.tugs'), 'id'), $bookedTugs))->toBe([])
        ->and($offered->json('options.0.pilot.id'))->not->toBe($plan->recommendationOption->pilot_user_id);

    // A solve that was already on its way for both requests ends without touching either version (CT-10 v1.3).
    $versions = Recommendation::query()->orderBy('id')->pluck('status', 'id')->all();
    $run = solveFor($neighbour, $request);
    expect($run->status)->toBe(SolverRunStatus::Error)
        ->and($run->result_detail['failure_reason']['error_category'])->toBe('PRECONDITION_FAILED')
        ->and(Recommendation::query()->orderBy('id')->pluck('status', 'id')->all())->toBe($versions)
        ->and($plan->fresh()->status->value)->toBe('CONFIRMED');
});
