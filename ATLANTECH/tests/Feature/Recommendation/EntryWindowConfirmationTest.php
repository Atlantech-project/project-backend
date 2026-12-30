<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestStatusHistory;
use App\Modules\Environment\Enums\ForecastRunPullType;
use App\Modules\Environment\Models\ForecastRun;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Enums\Part1RunOutcome;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Enums\SolverRunTriggerType;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\Part2TriggerInbox;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * P4-J3: POST /api/v1/entry-window-proposals/{id}/confirm (FR-EW-10, FR-EW-11, CT-10 `NEW_REQUEST`). Rolled back after
 * each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->publisher = AiJobPublisher::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
    PortSetting::query()->updateOrCreate(['setting_key' => 'part1_stored_data_max_age_hours'], ['setting_value' => '48', 'value_type' => 'INT']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A customs-approved request whose latest Part 1 run stored a proposal with one window tomorrow.
 *
 * @return array{request: BerthingRequest, proposal: EntryWindowProposal, window: FeasibleWindow}
 */
function confirmableCase(string $vesselTypeCode = 'BULK_CARRIER'): array
{
    $type = VesselType::query()->where('code', $vesselTypeCode)->first() ?? VesselType::factory()->create(['code' => $vesselTypeCode]);
    $request = BerthingRequest::factory()->create([
        'status' => S::CustomsApproved,
        'vessel_id' => Vessel::factory()->create(['vessel_type_id' => $type->id])->id,
    ]);
    $forecast = ForecastRun::factory()->create([
        'pull_type' => ForecastRunPullType::OnDemand, 'berthing_request_id' => $request->id,
        'pulled_at' => now()->subHour(), 'horizon_start' => now()->subHour(), 'horizon_end' => now()->addDays(5),
    ]);
    $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id, 'forecast_run_id' => $forecast->id]);
    $window = FeasibleWindow::factory()->create([
        'proposal_id' => $proposal->id, 'window_start' => now()->addDay(), 'window_end' => now()->addDay()->addHours(4),
    ]);
    confirmationPart1Run($request, ['outcome' => Part1RunOutcome::WindowsFound, 'entry_window_proposal_id' => $proposal->id]);

    return ['request' => $request->fresh(), 'proposal' => $proposal->fresh(), 'window' => $window->fresh()];
}

/**
 * @param  array<string, mixed>  $attributes
 */
function confirmationPart1Run(BerthingRequest $request, array $attributes = []): Part1Run
{
    return Part1Run::factory()->create($attributes + ['berthing_request_id' => $request->id, 'status' => RunStatus::Done]);
}

/**
 * @param  array<string, mixed>  $body
 */
function postWindowConfirmation(mixed $test, array $case, array $body = []): TestResponse
{
    return $test->actingAs($test->staff, 'web')->postJson(
        "/api/v1/entry-window-proposals/{$case['proposal']->id}/confirm",
        $body + ['window_id' => $case['window']->id, 'version' => VersionToken::of($case['proposal'])],
    );
}

function expectWindowNotConfirmed(mixed $test, array $case, S $status = S::CustomsApproved): void
{
    expect($case['proposal']->fresh()->confirmed_window_id)->toBeNull()
        ->and($case['request']->fresh()->status)->toBe($status)
        ->and(Part2HeldTrigger::query()->count())->toBe(0);
    $test->publisher->assertNothingPublished();
}

it('confirms the window and asks for the recommendation after the commit', function () {
    $case = confirmableCase();

    postWindowConfirmation($this, $case)->assertOk()->assertJsonPath('status', 'ENTRY_WINDOW_CONFIRMED');

    $proposal = $case['proposal']->fresh();
    $run = SolverRun::query()->latest('id')->first();
    $sent = $this->publisher->published(AiJobType::Part2Solve);

    expect($proposal->status)->toBe(EntryWindowProposalStatus::Confirmed)
        ->and($proposal->confirmed_window_id)->toBe($case['window']->id)
        ->and($proposal->confirmed_by)->toBe($this->staff->id)
        ->and($proposal->confirmed_at)->not->toBeNull()
        ->and($case['request']->fresh()->status)->toBe(S::EntryWindowConfirmed)
        ->and(BerthingRequestStatusHistory::query()->where('berthing_request_id', $case['request']->id)->where('to_status', S::EntryWindowConfirmed)->count())->toBe(1)
        ->and(AuditLog::query()->where('entity_type', 'entry_window_proposals')->where('entity_id', $proposal->id)->where('action', AuditLogAction::Update)->sole()->actor_id)->toBe($this->staff->id)
        ->and($run->status)->toBe(SolverRunStatus::Queued)
        ->and($run->trigger_type)->toBe(SolverRunTriggerType::NewRequest)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]['payload']['triggers'])->toBe([['trigger_type' => 'NEW_REQUEST', 'berthing_request_ids' => [$case['request']->id]]]);
});

it('holds the trigger while another solve is active', function () {
    $case = confirmableCase();
    SolverRun::factory()->create(['status' => SolverRunStatus::Running]);

    postWindowConfirmation($this, $case)->assertOk();

    expect(Part2HeldTrigger::query()->count())->toBe(1);
    $this->publisher->assertNothingPublished();
});

it('confirms a container ship without a BAPLIE and starts no solve', function () {
    $case = confirmableCase('CONTAINER');

    postWindowConfirmation($this, $case)->assertOk();

    expect($case['request']->fresh()->status)->toBe(S::EntryWindowConfirmed)
        ->and(SolverRun::query()->count())->toBe(0);
    $this->publisher->assertNothingPublished();
});

it('refuses with the reason and changes nothing', function (string $reason, Closure $arrange) {
    $case = confirmableCase();
    $case = $arrange($case) + $case;

    postWindowConfirmation($this, $case)
        ->assertStatus(409)
        ->assertJsonPath('message_key', $reason === 'illegal_transition' ? 'errors.berthing_requests.illegal_transition' : "errors.entry_windows.{$reason}");

    $audit = AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->where('entity_type', 'entry_window_proposals')->sole();

    expect($audit->after_state['reason'])->toBe($reason);
    expectWindowNotConfirmed($this, $case, $case['request']->fresh()->status);
})->with([
    'a later run failed' => ['not_latest_result', function (array $case): array {
        confirmationPart1Run($case['request'], ['status' => RunStatus::Failed]);

        return [];
    }],
    'a later run is queued' => ['not_latest_result', function (array $case): array {
        confirmationPart1Run($case['request'], ['status' => RunStatus::Queued]);

        return [];
    }],
    'a later run had no data' => ['not_latest_result', function (array $case): array {
        confirmationPart1Run($case['request'], ['outcome' => Part1RunOutcome::EnvDataUnavailable]);

        return [];
    }],
    'a window of another proposal' => ['not_latest_result', fn (): array => ['window' => FeasibleWindow::factory()->create()]],
    'the latest result has no feasible window' => ['not_latest_result', function (array $case): array {
        $empty = EntryWindowProposal::factory()->create(['berthing_request_id' => $case['request']->id, 'forecast_run_id' => $case['proposal']->forecast_run_id]);
        confirmationPart1Run($case['request'], ['outcome' => Part1RunOutcome::NoFeasibleWindow, 'entry_window_proposal_id' => $empty->id]);

        return ['proposal' => $empty->fresh()];
    }],
    'all windows rejected' => ['not_open', function (array $case): array {
        DB::table('entry_window_proposals')->where('id', $case['proposal']->id)->update([
            'status' => 'REJECTED', 'rejection_reason' => 'Swell', 'rejected_by' => test()->staff->id, 'rejected_at' => now(),
        ]);

        return ['proposal' => $case['proposal']->fresh()];
    }],
    'the window ended' => ['window_passed', function (array $case): array {
        $case['window']->forceFill(['window_start' => now()->subHours(5), 'window_end' => now()->subHour()])->save();

        return [];
    }],
    'a newer forecast' => ['forecast_outdated', function (array $case): array {
        ForecastRun::factory()->create(['pulled_at' => now(), 'horizon_start' => now(), 'horizon_end' => now()->addDays(5)]);

        return [];
    }],
    'the request moved on' => ['illegal_transition', function (array $case): array {
        DB::table('berthing_requests')->where('id', $case['request']->id)->update(['status' => 'PLAN_CANCELLED']);

        return [];
    }],
]);

it('confirms only once', function () {
    $case = confirmableCase();
    postWindowConfirmation($this, $case)->assertOk();

    postWindowConfirmation($this, $case)->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT');
    postWindowConfirmation($this, ['proposal' => $case['proposal']->fresh()] + $case)
        ->assertStatus(409)
        ->assertJsonPath('message_key', 'errors.berthing_requests.illegal_transition');

    expect($this->publisher->published(AiJobType::Part2Solve))->toHaveCount(1);
});

it('refuses a stale version once', function () {
    $case = confirmableCase();

    postWindowConfirmation($this, $case, ['version' => '2020-01-01T00:00:00.000000Z'])->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT');

    expect(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->count())->toBe(1);
    expectWindowNotConfirmed($this, $case);
});

it('is for Port Authority Staff only', function () {
    $case = confirmableCase();
    $this->staff = makeUserWithRole(Role::MarineSafetyOfficer);

    postWindowConfirmation($this, $case)->assertForbidden();

    expectWindowNotConfirmed($this, $case);
});

it('validates the window', function (mixed $windowId) {
    $case = confirmableCase();

    postWindowConfirmation($this, $case, ['window_id' => $windowId])->assertStatus(422)->assertJsonValidationErrors('window_id');

    expectWindowNotConfirmed($this, $case);
})->with(['missing' => null, 'unknown' => 999999, 'not a number' => 'first']);

it('stores nothing when the trigger cannot be stored', function () {
    $case = confirmableCase();
    $this->mock(Part2TriggerInbox::class)->shouldReceive('submit')->andThrow(new RuntimeException('no inbox'));

    postWindowConfirmation($this, $case)->assertStatus(500);

    expect($case['proposal']->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed);
    expectWindowNotConfirmed($this, $case);
});
