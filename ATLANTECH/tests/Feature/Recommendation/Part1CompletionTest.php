<?php

use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\CompletionRouter;
use App\Modules\AiBridge\Completion\CompletionValidator;
use App\Modules\AiBridge\Completion\RoutingResult;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Events\AiResultHandled;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\AiBridge\Services\StaleRunSweeper;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * P4-J2: the PART1_RUN completion (CT-14, FR-EW-08). A result with a proposal replaces the request's earlier ones.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->request = BerthingRequest::factory()->create(['status' => BerthingRequestStatus::CustomsApproved]);
    $this->earlier = proposalOf($this->request);
    $this->events = [];
    Event::listen([AiResultHandled::class, AiRunFailed::class], fn (object $event) => $this->events[] = $event);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function proposalOf(BerthingRequest $request): EntryWindowProposal
{
    return EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id]);
}

/**
 * A run as the worker leaves it when it finishes.
 */
function finishedRunOf(BerthingRequest $request, ?EntryWindowProposal $proposal, string $outcome = 'WINDOWS_FOUND'): Part1Run
{
    $run = Part1Run::factory()->create(['berthing_request_id' => $request->id, 'started_at' => now()->subMinute(), 'finished_at' => now()]);
    $run->forceFill(['status' => RunStatus::Done, 'outcome' => $outcome, 'entry_window_proposal_id' => $proposal?->id])->save();

    return $run;
}

function routePart1(Part1Run $run): RoutingResult
{
    $message = completionJson([
        'run_id' => $run->id,
        'outcome' => $run->outcome->value,
        'entry_window_proposal_id' => $run->entry_window_proposal_id,
    ]);

    return app(CompletionRouter::class)->route(app(CompletionValidator::class)->parse($message));
}

function confirmProposal(EntryWindowProposal $proposal): void
{
    $window = FeasibleWindow::factory()->create(['proposal_id' => $proposal->id]);
    $proposal->update([
        'status' => EntryWindowProposalStatus::Confirmed,
        'confirmed_window_id' => $window->id,
        'confirmed_by' => makeUserWithRole(null)->id,
        'confirmed_at' => now(),
    ]);
}

function proposalAudits(EntryWindowProposal $proposal)
{
    return AuditLog::query()->where('entity_type', 'entry_window_proposals')->where('entity_id', $proposal->id)->get();
}

it('replaces the earlier proposal of the request, audited, and leaves the others', function (string $outcome) {
    $other = proposalOf(BerthingRequest::factory()->create());
    $new = proposalOf($this->request);

    expect(routePart1(finishedRunOf($this->request, $new, $outcome)))->toBe(RoutingResult::Handled)
        ->and($this->earlier->fresh()->status)->toBe(EntryWindowProposalStatus::Replaced)
        ->and($new->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed)
        ->and($other->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed)
        ->and($this->request->fresh()->status)->toBe(BerthingRequestStatus::CustomsApproved)
        ->and($this->events)->toHaveCount(1)
        ->and($this->events[0])->toBeInstanceOf(AiResultHandled::class)
        ->and($this->events[0]->outcome)->toBe($outcome);

    $audit = proposalAudits($this->earlier)->sole();
    expect($audit->actor_id)->toBeNull()
        ->and($audit->after_state['status'])->toBe('REPLACED');
})->with(['WINDOWS_FOUND', 'NO_FEASIBLE_WINDOW']);

it('changes nothing the second time a result arrives', function () {
    $run = finishedRunOf($this->request, proposalOf($this->request));
    routePart1($run);
    $audits = AuditLog::query()->count();

    expect(app(CompletionRouter::class)->route(CompletionMessage::forRun(RunJobType::Part1Run, $run->id)))->toBe(RoutingResult::Skipped)
        ->and(AuditLog::query()->count())->toBe($audits)
        ->and($this->events)->toHaveCount(1);
});

it('changes nothing when the environmental data was unavailable', function () {
    routePart1(finishedRunOf($this->request, null, 'ENV_DATA_UNAVAILABLE'));

    expect($this->earlier->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed)
        ->and(proposalAudits($this->earlier))->toBeEmpty();
});

it('keeps the newer proposal when an older run is handled late', function () {
    $older = finishedRunOf($this->request, proposalOf($this->request));
    $newest = proposalOf($this->request);
    finishedRunOf($this->request, $newest);

    routePart1($older);

    expect($newest->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed)
        ->and($older->entryWindowProposal->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed)
        ->and($this->earlier->fresh()->status)->toBe(EntryWindowProposalStatus::Replaced);
});

it('replaces a CONFIRMED proposal only while the request is CUSTOMS_APPROVED', function (BerthingRequestStatus $status, EntryWindowProposalStatus $expected) {
    confirmProposal($this->earlier);
    // Past BerthingRequestTransitions: only the status the handler reads matters here.
    DB::table('berthing_requests')->where('id', $this->request->id)->update(['status' => $status->value]);

    routePart1(finishedRunOf($this->request, proposalOf($this->request)));

    expect($this->earlier->fresh()->status)->toBe($expected);
})->with([
    'reopened' => [BerthingRequestStatus::CustomsApproved, EntryWindowProposalStatus::Replaced],
    'still confirmed' => [BerthingRequestStatus::EntryWindowConfirmed, EntryWindowProposalStatus::Confirmed],
]);

it('leaves a REJECTED proposal and its reason', function () {
    $this->earlier->update([
        'status' => EntryWindowProposalStatus::Rejected,
        'rejection_reason' => 'Windows do not suit the vessel.',
        'rejected_by' => makeUserWithRole(null)->id,
        'rejected_at' => now(),
    ]);

    routePart1(finishedRunOf($this->request, proposalOf($this->request)));

    expect($this->earlier->fresh()->status)->toBe(EntryWindowProposalStatus::Rejected);
});

it('changes nothing for a run its worker failed, and reports the failure', function () {
    $run = Part1Run::factory()->create(['berthing_request_id' => $this->request->id]);
    $run->forceFill(['status' => RunStatus::Failed])->save();

    app(CompletionRouter::class)->route(CompletionMessage::forRun(RunJobType::Part1Run, $run->id));

    expect($this->earlier->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed)
        ->and($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and(collect($this->events)->filter(fn (object $event): bool => $event instanceof AiRunFailed))->toHaveCount(1);
});

it('changes nothing for a run the stale sweep timed out', function () {
    $run = Part1Run::factory()->create(['berthing_request_id' => $this->request->id, 'started_at' => now()->subSeconds(1801)]);
    $run->forceFill(['status' => RunStatus::Running])->save();
    config(['ai.run_stale_after_seconds' => 1800]);
    app(StaleRunSweeper::class)->sweep();

    app(CompletionRouter::class)->route(CompletionMessage::forRun(RunJobType::Part1Run, $run->id));

    expect($this->earlier->fresh()->status)->toBe(EntryWindowProposalStatus::Proposed)
        ->and($run->fresh()->status)->toBe(RunStatus::Failed);
});
