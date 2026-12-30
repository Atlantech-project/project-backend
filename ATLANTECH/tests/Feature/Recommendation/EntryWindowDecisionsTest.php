<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Enums\Part1RunOutcome;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\Part1Run;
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

function refusedAttempts(EntryWindowProposal $proposal): int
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
        ->and(refusedAttempts($proposal))->toBe(1);
});

it('refuses when there is nothing to reject', function (Closure $arrange, string $messageKey) {
    $proposal = decidableProposal($this->request);
    $arrange->call($this, $proposal);
    $proposal->refresh();
    $status = $proposal->status;

    rejectWindows($this, $proposal)->assertConflict()->assertJsonPath('message_key', $messageKey);

    expect($proposal->fresh()->status)->toBe($status)
        ->and(refusedAttempts($proposal))->toBe(1);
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
