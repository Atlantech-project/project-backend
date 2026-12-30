<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Completion\CompletionRouter;
use App\Modules\AiBridge\Completion\CompletionValidator;
use App\Modules\AiBridge\Completion\RoutingResult;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Mock\CompletionSender;
use App\Modules\AiBridge\Mock\MockWorker;
use App\Modules\AiBridge\Mock\MockWorkResult;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Environment\Enums\ForecastRunPullType;
use App\Modules\Environment\Models\ForecastRun;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEventStore;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Services\Part2TriggerInbox;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\AiSeedSpecSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
 * P4-K1, P4-K3: a Part 2 solve from the trigger, or from the regenerate endpoint, to the SSE event, with the mock worker in
 * the place of `w_part2`.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    Redis::connection()->del(config('realtime.stream_key'));
    $this->publisher = AiJobPublisher::fake();
    $this->completions = CompletionSender::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->terminal = Terminal::factory()->create();
    $this->bulkCarrier = VesselType::factory()->create(['code' => 'BULK_CARRIER']);
    DB::table('berth_terminals')->insert(['berth_id' => Berth::factory()->create(['status' => 'ACTIVE'])->id, 'terminal_id' => $this->terminal->id]);
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
    // The mock needs the rationale templates and the objective terms.
    $this->seed(AiSeedSpecSeeder::class);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function requestReadyForPart2(string $vesselName): BerthingRequest
{
    $request = BerthingRequest::factory()->create([
        'status' => S::EntryWindowConfirmed,
        'requested_terminal_id' => test()->terminal->id,
        'vessel_id' => Vessel::factory()->create(['name' => $vesselName, 'vessel_type_id' => test()->bulkCarrier->id])->id,
    ]);
    $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id]);
    $window = FeasibleWindow::factory()->create(['proposal_id' => $proposal->id, 'window_start' => '2027-03-10 08:00:00', 'window_end' => '2027-03-10 12:00:00']);
    DB::table('entry_window_proposals')->where('id', $proposal->id)->update([
        'status' => 'CONFIRMED', 'confirmed_window_id' => $window->id, 'confirmed_by' => test()->staff->id, 'confirmed_at' => now(),
    ]);

    return $request;
}

function askForSolve(BerthingRequest ...$requests): void
{
    DB::transaction(fn () => app(Part2TriggerInbox::class)->submit(Part2Trigger::newRequest(array_column($requests, 'id'))));
}

/**
 * The mock worker takes the last solve sent, and the Backend handles the completion message it sent back.
 */
function playLastSolve(): void
{
    $job = collect(test()->publisher->published(AiJobType::Part2Solve))->last();
    expect(app(MockWorker::class)->process('queue:part2', json_encode($job)))->toBe(MockWorkResult::Sent);

    $message = json_encode(collect(test()->completions->sent())->last());
    expect(app(CompletionRouter::class)->route(app(CompletionValidator::class)->parse($message)))->toBe(RoutingResult::Handled);
}

/**
 * @return list<array<string, mixed>> The Part 2 events, without their time.
 */
function part2Events(): array
{
    return collect(app(SseEventStore::class)->wait('0-0', 10))
        ->whereIn('event', [SseEventType::RecommendationReady->value, SseEventType::RunFailed->value])
        ->map(fn ($entry): array => ['event' => $entry->event] + array_diff_key(json_decode($entry->data, true), ['at' => null]))
        ->values()->all();
}

it('ends in a generated recommendation', function (string $scenario) {
    $request = requestReadyForPart2("MSC Aurora [MOCK:{$scenario}]");

    askForSolve($request);
    playLastSolve();

    expect($request->fresh()->status)->toBe(S::RecommendationGenerated)
        ->and(part2Events())->toBe([[
            'event' => 'RECOMMENDATION_READY', 'entity' => 'berthing_request', 'id' => $request->id,
            'recommendation_id' => Recommendation::query()->sole()->id, 'status' => 'RECOMMENDATION_GENERATED',
        ]]);
})->with(['SOLVED', 'FIFO_FALLBACK']);

it('ends in RUN_FAILED and an unchanged request', function (string $scenario, ?string $category) {
    $request = requestReadyForPart2("MSC Aurora [MOCK:{$scenario}]");

    askForSolve($request);
    playLastSolve();

    expect($request->fresh()->status)->toBe(S::EntryWindowConfirmed)
        ->and(Recommendation::query()->count())->toBe(0)
        ->and(part2Events())->toBe([[
            'event' => 'RUN_FAILED', 'entity' => 'berthing_request', 'id' => $request->id, 'run_type' => 'PART2', 'error_category' => $category,
        ]]);
})->with(['no plan' => ['NO_FEASIBLE_PLAN', null], 'failure' => ['GENERATION_FAILED', 'INTERNAL_ERROR']]);

it('solves the requests that waited for the first solve in a second one', function () {
    [$first, $second, $third] = [requestReadyForPart2('MSC Aurora'), requestReadyForPart2('Nile Trader'), requestReadyForPart2('Delta Star')];

    askForSolve($first);
    askForSolve($second);
    askForSolve($third);
    expect($this->publisher->published(AiJobType::Part2Solve))->toHaveCount(1);

    playLastSolve();
    expect($this->publisher->published(AiJobType::Part2Solve))->toHaveCount(2)
        ->and(Part2HeldTrigger::query()->count())->toBe(0);

    playLastSolve();
    expect($this->publisher->published(AiJobType::Part2Solve))->toHaveCount(2)
        ->and(array_column(part2Events(), 'id'))->toBe([$first->id, $second->id, $third->id])
        ->and($third->fresh()->status)->toBe(S::RecommendationGenerated);
});

it('regenerates a recommendation: the new version is current and the old one is REPLACED', function () {
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'])->actingAs($this->staff, 'web');
    $request = requestReadyForPart2('MSC Aurora');
    $url = "/api/v1/berthing-requests/{$request->id}/recommendation";
    usePortProfile();
    askForSolve($request);
    playLastSolve();
    $first = $this->getJson($url)->assertOk()->json();

    $this->postJson("{$url}/regenerate", ['version' => $first['version']])->assertStatus(202);
    playLastSolve();

    $second = $this->getJson($url)->assertOk()->json();
    $replaced = AuditLog::query()->where('entity_type', 'recommendations')->where('entity_id', $first['recommendation_id'])->sole();

    expect($second['recommendation_id'])->toBeGreaterThan($first['recommendation_id'])
        ->and($second['version_no'])->toBe(2)
        ->and(array_column($second['versions'], 'status', 'version_no'))->toBe([2 => 'PENDING_REVIEW', 1 => 'REPLACED'])
        ->and($replaced->after_state['replaced_by_recommendation_id'])->toBe($second['recommendation_id'])
        ->and($request->fresh()->status)->toBe(S::RecommendationGenerated)
        ->and(array_column(part2Events(), 'recommendation_id'))->toBe([$first['recommendation_id'], $second['recommendation_id']]);
});

it('keeps the old version when the regeneration finds no plan', function () {
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'])->actingAs($this->staff, 'web');
    $request = requestReadyForPart2('MSC Aurora');
    askForSolve($request);
    playLastSolve();
    $version = Recommendation::query()->sole();
    Vessel::query()->whereKey($request->vessel_id)->update(['name' => 'MSC Aurora [MOCK:NO_FEASIBLE_PLAN]']);

    $this->postJson("/api/v1/berthing-requests/{$request->id}/recommendation/regenerate", ['version' => VersionToken::of($version)])->assertStatus(202);
    playLastSolve();

    expect(Recommendation::query()->sole()->status)->toBe(RecommendationStatus::PendingReview)
        ->and($request->fresh()->status)->toBe(S::RecommendationGenerated)
        ->and(array_column(part2Events(), 'event'))->toBe(['RECOMMENDATION_READY', 'RUN_FAILED']);
});

it('ends in a generated recommendation after a window confirmation', function () {
    PortSetting::query()->updateOrCreate(['setting_key' => 'part1_stored_data_max_age_hours'], ['setting_value' => '48', 'value_type' => 'INT']);
    $request = BerthingRequest::factory()->create([
        'status' => S::CustomsApproved,
        'requested_terminal_id' => $this->terminal->id,
        'vessel_id' => Vessel::factory()->create(['name' => 'MSC Aurora', 'vessel_type_id' => $this->bulkCarrier->id])->id,
    ]);
    $forecast = ForecastRun::factory()->create([
        'berthing_request_id' => $request->id, 'pull_type' => ForecastRunPullType::OnDemand,
        'pulled_at' => now(), 'horizon_start' => now(), 'horizon_end' => now()->addDays(5),
    ]);
    $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id, 'forecast_run_id' => $forecast->id])->fresh();
    $window = FeasibleWindow::factory()->create([
        'proposal_id' => $proposal->id, 'window_start' => now()->addDay(), 'window_end' => now()->addDay()->addHours(4),
    ]);
    Part1Run::factory()->create(['berthing_request_id' => $request->id, 'status' => RunStatus::Done, 'entry_window_proposal_id' => $proposal->id]);
    config(['sanctum.stateful' => ['localhost:5173']]);

    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'])
        ->actingAs($this->staff, 'web')
        ->postJson("/api/v1/entry-window-proposals/{$proposal->id}/confirm", ['window_id' => $window->id, 'version' => VersionToken::of($proposal)])
        ->assertOk();
    playLastSolve();

    expect($request->fresh()->status)->toBe(S::RecommendationGenerated);
});
