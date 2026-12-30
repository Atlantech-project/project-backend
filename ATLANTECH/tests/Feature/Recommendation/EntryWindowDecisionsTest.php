<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Enums\Part1RunOutcome;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\Part1RunQueue;
use App\Modules\Recommendation\Services\Part2TriggerInbox;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * P4-J4: the staff decisions on entry windows (FR-EW-12 to FR-EW-14, SM-4). Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->fake = AiJobPublisher::fake();
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->request = BerthingRequest::factory()->create(['status' => BerthingRequestStatus::CustomsApproved]);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A finished run of the request with its proposal.
 */
function decidableProposal(BerthingRequest $request, Part1RunOutcome $outcome = Part1RunOutcome::WindowsFound): EntryWindowProposal
{
    $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id])->refresh();
    Part1Run::factory()->create(['berthing_request_id' => $request->id])
        ->forceFill(['status' => RunStatus::Done, 'outcome' => $outcome, 'entry_window_proposal_id' => $proposal->id])
        ->save();

    return $proposal;
}

/**
 * @param  array<string, mixed>  $body  Over a current version and a reason.
 */
function rejectWindows(mixed $test, EntryWindowProposal $proposal, array $body = []): TestResponse
{
    return $test->actingAs($test->staff, 'web')->postJson(
        "/api/v1/entry-window-proposals/{$proposal->id}/reject",
        [...['version' => VersionToken::of($proposal), 'reason' => 'The agent asked for another day'], ...$body],
    );
}

function rejectRefusals(EntryWindowProposal $proposal): int
{
    return AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)
        ->where('entity_type', 'entry_window_proposals')->where('entity_id', $proposal->id)->count();
}

it('rejects all windows with a reason and leaves the request CUSTOMS_APPROVED', function (Part1RunOutcome $outcome) {
    $proposal = decidableProposal($this->request, $outcome);

    rejectWindows($this, $proposal)->assertOk()
        ->assertJsonPath('proposal.status', 'REJECTED')
        ->assertJsonPath('proposal.id', $proposal->id);

    $rejected = $proposal->fresh();
    expect($rejected->status)->toBe(EntryWindowProposalStatus::Rejected)
        ->and($rejected->rejection_reason)->toBe('The agent asked for another day')
        ->and($rejected->rejected_by)->toBe($this->staff->id)
        ->and($rejected->rejected_at)->not->toBeNull()
        ->and($this->request->fresh()->status)->toBe(BerthingRequestStatus::CustomsApproved)
        ->and(AuditLog::query()->where('action', AuditLogAction::Update)->where('entity_type', 'entry_window_proposals')->where('entity_id', $proposal->id)->count())->toBe(1);
})->with([Part1RunOutcome::WindowsFound, Part1RunOutcome::NoFeasibleWindow]);

it('needs a reason of at most 500 characters and a version', function (array $body, string $field) {
    $proposal = decidableProposal($this->request);

    rejectWindows($this, $proposal, $body)->assertUnprocessable()->assertJsonValidationErrorFor($field);

    expect($proposal->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed);
})->with([
    'no reason' => [['reason' => null], 'reason'],
    'blank reason' => [['reason' => '   '], 'reason'],
    'long reason' => [['reason' => str_repeat('a', 501)], 'reason'],
    'no version' => [['version' => null], 'version'],
]);

it('refuses a stale version', function () {
    $proposal = decidableProposal($this->request);

    rejectWindows($this, $proposal, ['version' => '2020-01-01T00:00:00.000000Z'])
        ->assertConflict()->assertJsonPath('code', 'VERSION_CONFLICT');

    expect($proposal->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed)
        ->and(rejectRefusals($proposal))->toBe(1);
});

it('refuses when there is nothing to reject', function (Closure $arrange, string $messageKey) {
    $proposal = decidableProposal($this->request);
    $arrange->call($this, $proposal);
    $proposal->refresh();
    $status = $proposal->status;

    rejectWindows($this, $proposal)->assertConflict()->assertJsonPath('message_key', $messageKey);

    expect($proposal->fresh()->status)->toBe($status)
        ->and(rejectRefusals($proposal))->toBe(1);
})->with([
    'already rejected' => [
        fn (EntryWindowProposal $proposal) => $proposal->update(['status' => EntryWindowProposalStatus::Rejected, 'rejection_reason' => 'Before', 'rejected_by' => $this->staff->id, 'rejected_at' => now()]),
        'errors.entry_windows.not_open',
    ],
    'replaced' => [
        fn (EntryWindowProposal $proposal) => $proposal->update(['status' => EntryWindowProposalStatus::Replaced]),
        'errors.entry_windows.not_open',
    ],
    'a newer run is queued' => [
        fn () => Part1Run::factory()->create(['berthing_request_id' => $this->request->id]),
        'errors.entry_windows.not_latest_result',
    ],
    'the latest run failed' => [
        fn () => Part1Run::factory()->create(['berthing_request_id' => $this->request->id])->forceFill(['status' => RunStatus::Failed])->save(),
        'errors.entry_windows.not_latest_result',
    ],
    'the window is already confirmed for the request' => [
        fn () => BerthingRequest::changingStatus(fn () => $this->request->forceFill(['status' => BerthingRequestStatus::EntryWindowConfirmed])->save()),
        'errors.berthing_requests.illegal_transition',
    ],
]);

it('lets only Port Authority Staff reject', function () {
    $proposal = decidableProposal($this->request);
    $this->staff = makeUserWithRole(Role::PortGm);

    rejectWindows($this, $proposal)->assertForbidden();

    expect($proposal->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed);
});

it('answers 401 to a guest and 404 for an unknown proposal', function () {
    $proposal = decidableProposal($this->request);

    $this->postJson("/api/v1/entry-window-proposals/{$proposal->id}/reject", [])->assertUnauthorized();
    $this->actingAs($this->staff, 'web')->postJson('/api/v1/entry-window-proposals/999999/reject', [])->assertNotFound();
});

function recomputeWindows(mixed $test, ?string $version = null): TestResponse
{
    $request = $test->request->fresh();

    return $test->actingAs($test->staff, 'web')->postJson(
        "/api/v1/berthing-requests/{$request->id}/recompute-windows",
        ['version' => $version ?? VersionToken::of($request)],
    );
}

it('queues a new run for the request and leaves its proposals', function (Part1RunOutcome $outcome) {
    $proposal = decidableProposal($this->request, $outcome);

    $response = recomputeWindows($this)->assertStatus(202)
        ->assertJsonPath('status', 'CUSTOMS_APPROVED')
        ->assertJsonPath('part1_run.status', 'QUEUED');

    $run = Part1Run::query()->findOrFail($response->json('part1_run.id'));
    $published = $this->fake->published(AiJobType::Part1Run);

    expect($run->berthing_request_id)->toBe($this->request->id)
        ->and($proposal->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed)
        ->and($published)->toHaveCount(1)
        ->and($published[0])->toMatchArray([
            'run_id' => $run->id,
            'triggered_by_user_id' => $this->staff->id,
            'payload' => ['berthing_request_id' => $this->request->id, 'reason' => 'RECOMPUTE'],
        ]);
})->with([Part1RunOutcome::WindowsFound, Part1RunOutcome::NoFeasibleWindow, Part1RunOutcome::EnvDataUnavailable]);

it('replaces a run that is still queued or running', function (RunStatus $status) {
    $older = Part1Run::factory()->create(['berthing_request_id' => $this->request->id]);
    $older->forceFill(['status' => $status])->save();

    recomputeWindows($this)->assertStatus(202);

    expect($older->fresh()->status)->toBe(RunStatus::Replaced);
})->with([RunStatus::Queued, RunStatus::Running]);

it('refuses a recompute in another status', function (BerthingRequestStatus $status) {
    BerthingRequest::changingStatus(fn () => $this->request->forceFill(['status' => $status])->save());

    recomputeWindows($this)->assertConflict()->assertJsonPath('message_key', 'errors.berthing_requests.illegal_transition');

    expect(Part1Run::query()->where('berthing_request_id', $this->request->id)->count())->toBe(0)
        ->and($this->fake->published(AiJobType::Part1Run))->toBeEmpty()
        ->and(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->where('entity_type', 'berthing_requests')->where('entity_id', $this->request->id)->count())->toBe(1);
})->with([
    BerthingRequestStatus::PreliminaryApproved,
    BerthingRequestStatus::EntryWindowConfirmed,
    BerthingRequestStatus::RecommendationGenerated,
]);

it('refuses a recompute with a stale version or by another role', function () {
    recomputeWindows($this, '2020-01-01T00:00:00.000000Z')->assertConflict()->assertJsonPath('code', 'VERSION_CONFLICT');

    $this->staff = makeUserWithRole(Role::PortGm);
    recomputeWindows($this)->assertForbidden();

    expect(Part1Run::query()->where('berthing_request_id', $this->request->id)->count())->toBe(0);
});

/**
 * Moves the request to `$status` with a confirmed window.
 */
function confirmedWindow(mixed $test, BerthingRequestStatus $status): EntryWindowProposal
{
    $proposal = decidableProposal($test->request);
    $window = FeasibleWindow::factory()->create(['proposal_id' => $proposal->id]);
    $proposal->update([
        'status' => EntryWindowProposalStatus::Confirmed, 'confirmed_window_id' => $window->id,
        'confirmed_by' => $test->staff->id, 'confirmed_at' => now(),
    ]);
    BerthingRequest::changingStatus(fn () => $test->request->forceFill(['status' => $status])->save());

    return $proposal;
}

/**
 * A solve whose dispatched job names the requests.
 */
function solveOf(array $requestIds, SolverRunStatus $status): SolverRun
{
    $run = SolverRun::factory()->create(['status' => $status, 'finished_at' => $status === SolverRunStatus::Optimal ? now() : null]);
    AiJobDispatch::factory()->create([
        'job_type' => RunJobType::Part2Solve,
        'run_id' => $run->id,
        'payload' => ['trigger_type' => 'NEW_REQUEST', 'triggers' => [['trigger_type' => 'NEW_REQUEST', 'berthing_request_ids' => $requestIds]]],
    ]);

    return $run;
}

function recommendationOfWindow(EntryWindowProposal $proposal, RecommendationStatus $status): Recommendation
{
    $request = $proposal->berthingRequest;

    return Recommendation::factory()->create([
        'solver_run_id' => solveOf([$request->id], SolverRunStatus::Optimal)->id,
        'berthing_request_id' => $request->id,
        'terminal_id' => $request->requested_terminal_id,
        'entry_window_proposal_id' => $proposal->id,
        'status' => $status,
    ]);
}

/**
 * @param  array<string, mixed>  $body  Over the current version and a reason.
 */
function reopenWindow(mixed $test, array $body = []): TestResponse
{
    $request = $test->request->fresh();

    return $test->actingAs($test->staff, 'web')->postJson(
        "/api/v1/berthing-requests/{$request->id}/reopen-window",
        [...['version' => VersionToken::of($request), 'reason' => 'The vessel is delayed'], ...$body],
    );
}

/**
 * @return list<string>
 */
function reopenRefusals(BerthingRequest $request): array
{
    return AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)
        ->where('entity_type', 'berthing_requests')->where('entity_id', $request->id)
        ->get()->map(fn (AuditLog $row): string => $row->after_state['reason'])->all();
}

it('reopens a confirmed window: back to CUSTOMS_APPROVED with a new run', function (BerthingRequestStatus $status) {
    $proposal = confirmedWindow($this, $status);

    $response = reopenWindow($this)->assertStatus(202)
        ->assertJsonPath('status', 'CUSTOMS_APPROVED')
        ->assertJsonPath('part1_run.status', 'QUEUED');

    $history = $this->request->berthingRequestStatusHistories()->latest('id')->first();
    $published = $this->fake->published(AiJobType::Part1Run);

    expect($this->request->fresh()->status)->toBe(BerthingRequestStatus::CustomsApproved)
        ->and($history->from_status)->toBe($status)
        ->and($history->to_status)->toBe(BerthingRequestStatus::CustomsApproved)
        ->and($history->note)->toBe('The vessel is delayed')
        ->and($history->changed_by)->toBe($this->staff->id)
        ->and($proposal->fresh()->status)->toBe(EntryWindowProposalStatus::Replaced)
        ->and(AuditLog::query()->where('action', AuditLogAction::Update)->where('entity_type', 'entry_window_proposals')->where('entity_id', $proposal->id)->count())->toBe(1)
        ->and($published)->toHaveCount(1)
        ->and($published[0])->toMatchArray([
            'run_id' => $response->json('part1_run.id'),
            'payload' => ['berthing_request_id' => $this->request->id, 'reason' => 'REOPEN'],
        ]);
})->with([BerthingRequestStatus::EntryWindowConfirmed, BerthingRequestStatus::RecommendationGenerated]);

it('invalidates the current recommendation, so the next solve can store a new one', function (RecommendationStatus $status) {
    $proposal = confirmedWindow($this, BerthingRequestStatus::RecommendationGenerated);
    $replaced = recommendationOfWindow($proposal, RecommendationStatus::Replaced);
    $current = recommendationOfWindow($proposal, $status);

    reopenWindow($this)->assertStatus(202);

    expect($current->fresh()->status)->toBe(RecommendationStatus::Invalidated)
        ->and($replaced->fresh()->status)->toBe(RecommendationStatus::Replaced)
        ->and(AuditLog::query()->where('entity_type', 'recommendations')->where('entity_id', $current->id)->count())->toBe(1)
        ->and(AuditLog::query()->where('entity_type', 'recommendations')->where('entity_id', $replaced->id)->count())->toBe(0)
        // `uq_rec_active` allows one current version per request.
        ->and(recommendationOfWindow($proposal, RecommendationStatus::PendingReview)->exists)->toBeTrue();
})->with([
    RecommendationStatus::PendingReview,
    RecommendationStatus::ModifiedByStaff,
    'left by a cancelled plan' => RecommendationStatus::Confirmed,
]);

it('refuses a reopen while a solve of the request is active', function (SolverRunStatus $status) {
    $proposal = confirmedWindow($this, BerthingRequestStatus::EntryWindowConfirmed);
    solveOf([$this->request->id], $status);

    reopenWindow($this)->assertConflict()->assertJsonPath('message_key', 'errors.entry_windows.solve_running');

    expect($this->request->fresh()->status)->toBe(BerthingRequestStatus::EntryWindowConfirmed)
        ->and($proposal->fresh()->status)->toBe(EntryWindowProposalStatus::Confirmed)
        ->and($this->fake->published(AiJobType::Part1Run))->toBeEmpty()
        ->and(reopenRefusals($this->request))->toBe(['solve_running']);
})->with([SolverRunStatus::Queued, SolverRunStatus::Running]);

it('reopens while a solve of another request runs, and drops the held trigger', function () {
    confirmedWindow($this, BerthingRequestStatus::EntryWindowConfirmed);
    $other = solveOf([$this->request->id + 1000], SolverRunStatus::Running);
    DB::transaction(fn () => app(Part2TriggerInbox::class)->submit(Part2Trigger::newRequest([$this->request->id])));

    reopenWindow($this)->assertStatus(202);

    $other->forceFill(['status' => SolverRunStatus::Optimal, 'finished_at' => now()])->save();
    expect(app(Part2TriggerInbox::class)->sendHeld())->toBeNull()
        ->and(Part2HeldTrigger::query()->count())->toBe(0);
});

it('refuses a reopen in another status', function (BerthingRequestStatus $status, string $messageKey) {
    BerthingRequest::changingStatus(fn () => $this->request->forceFill(['status' => $status])->save());

    reopenWindow($this)->assertConflict()->assertJsonPath('message_key', $messageKey);

    expect($this->request->fresh()->status)->toBe($status)
        ->and(reopenRefusals($this->request))->toHaveCount(1);
})->with([
    [BerthingRequestStatus::PreliminaryApproved, 'errors.berthing_requests.illegal_transition'],
    [BerthingRequestStatus::CustomsApproved, 'errors.berthing_requests.illegal_transition'],
    [BerthingRequestStatus::PlanConfirmed, 'errors.entry_windows.plan_confirmed'],
    [BerthingRequestStatus::PlanCancelled, 'errors.berthing_requests.illegal_transition'],
]);

it('refuses a reopen when a confirmed plan exists, whatever the status', function () {
    $this->request = confirmedPlan(null, null)['request'];
    BerthingRequest::changingStatus(fn () => $this->request->forceFill(['status' => BerthingRequestStatus::RecommendationGenerated])->save());

    reopenWindow($this)->assertConflict()->assertJsonPath('message_key', 'errors.entry_windows.plan_confirmed');
});

it('needs a reason to reopen', function (BerthingRequestStatus $status, ?string $reason) {
    confirmedWindow($this, $status);

    reopenWindow($this, ['reason' => $reason])->assertUnprocessable()->assertJsonValidationErrorFor('reason');

    expect($this->request->fresh()->status)->toBe($status);
})->with([BerthingRequestStatus::EntryWindowConfirmed, BerthingRequestStatus::RecommendationGenerated])
    ->with(['none' => null, 'blank' => '   ', 'long' => str_repeat('a', 501)]);

it('refuses a reopen with a stale version or by another role', function () {
    confirmedWindow($this, BerthingRequestStatus::EntryWindowConfirmed);

    reopenWindow($this, ['version' => '2020-01-01T00:00:00.000000Z'])->assertConflict()->assertJsonPath('code', 'VERSION_CONFLICT');

    $this->staff = makeUserWithRole(Role::PortGm);
    reopenWindow($this)->assertForbidden();

    expect($this->request->fresh()->status)->toBe(BerthingRequestStatus::EntryWindowConfirmed);
});

it('changes nothing when the new run cannot be queued', function () {
    $proposal = confirmedWindow($this, BerthingRequestStatus::RecommendationGenerated);
    $current = recommendationOfWindow($proposal, RecommendationStatus::PendingReview);
    $this->mock(Part1RunQueue::class)->shouldReceive('queue')->andThrow(new RuntimeException('No run'));

    reopenWindow($this)->assertServerError();

    expect($this->request->fresh()->status)->toBe(BerthingRequestStatus::RecommendationGenerated)
        ->and($proposal->fresh()->status)->toBe(EntryWindowProposalStatus::Confirmed)
        ->and($current->fresh()->status)->toBe(RecommendationStatus::PendingReview);
});

it('answers 401 to a guest and 404 for an unknown request', function (string $action) {
    $body = ['version' => VersionToken::of($this->request->fresh()), 'reason' => 'The vessel is delayed'];

    $this->postJson("/api/v1/berthing-requests/{$this->request->id}/{$action}", $body)->assertUnauthorized();
    $this->actingAs($this->staff, 'web')->postJson("/api/v1/berthing-requests/999999999/{$action}", $body)->assertNotFound();
})->with(['recompute-windows', 'reopen-window']);
