<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Support\VersionToken;

/**
 * The staff decisions on the entry windows of a berthing request, other than confirming one (P4-J4, SM-4).
 */
class EntryWindowDecisions
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly Part1RunQueue $part1Runs,
    ) {}

    /**
     * Recompute (FR-EW-13, SM-4): a new Part 1 run of a `CUSTOMS_APPROVED` request. A queued or running one becomes
     * `REPLACED` (`Part1RunQueue`). The proposals stay as they are until the new run brings one (P4-J2). One
     * transaction; a refusal is audited after the rollback.
     *
     * @param  string  $version  Of the request.
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     * @return array{request: BerthingRequest, run: Part1Run}
     *
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT when the request is not `CUSTOMS_APPROVED`.
     */
    public function recompute(BerthingRequest $request, string $version, User $actor, string $route): array
    {
        $outcome = $this->audit->transaction(function () use ($request, $version, $actor): ?array {
            // The vessel first, as every write of a request (BerthingRequestDecisions).
            Vessel::query()->sharedLock()->findOrFail($request->vessel_id);
            $locked = VersionToken::lockAndAssert($request, $version);

            if ($locked->status !== BerthingRequestStatus::CustomsApproved) {
                return null;
            }

            return ['request' => $locked, 'run' => $this->part1Runs->queue($locked, Part1RunReason::Recompute, $actor)];
        });

        if ($outcome === null) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, 'illegal_transition', $actor->id, $actor->username, $request->getTable(), $request->id);

            throw ApiProblemException::conflict('errors.berthing_requests.illegal_transition');
        }

        return $outcome;
    }

    /**
     * Reject all windows (FR-EW-12): the proposal becomes `REJECTED` with the reason; the request stays
     * `CUSTOMS_APPROVED`. Only the proposal of the latest run can be rejected, also when it has no window
     * (`NO_FEASIBLE_WINDOW`). One transaction; a refusal is audited after the rollback.
     *
     * @param  string  $version  Of the proposal the user is looking at.
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     * @return Part1Run The latest run, which carries the rejected proposal.
     *
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT for the request's status or a proposal that is not
     *                             open or not the latest result.
     */
    public function rejectAll(EntryWindowProposal $proposal, string $version, string $reason, User $actor, string $route): Part1Run
    {
        $outcome = $this->audit->transaction(function () use ($proposal, $version, $reason, $actor): Part1Run|string {
            // The request first, as every writer of its proposals (Part1CompletionHandler).
            $request = BerthingRequest::query()->lockForUpdate()->findOrFail($proposal->berthing_request_id);
            $locked = VersionToken::lockAndAssert($proposal, $version);

            if ($request->status !== BerthingRequestStatus::CustomsApproved) {
                return 'errors.berthing_requests.illegal_transition';
            }

            if ($locked->status !== EntryWindowProposalStatus::Proposed) {
                return 'errors.entry_windows.not_open';
            }

            // A newer run, still queued or finished without this proposal, makes it an old result.
            $latest = Part1Run::query()->where('berthing_request_id', $request->id)->latest('id')->first();

            if ($latest?->status !== RunStatus::Done || $latest->entry_window_proposal_id !== $locked->id) {
                return 'errors.entry_windows.not_latest_result';
            }

            $locked->update([
                'status' => EntryWindowProposalStatus::Rejected,
                'rejection_reason' => $reason,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
            ]);
            $this->audit->recordUpdated($locked, $actor->id);

            return $latest;
        });

        if (is_string($outcome)) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, str($outcome)->afterLast('.')->value(), $actor->id, $actor->username, $proposal->getTable(), $proposal->id);

            throw ApiProblemException::conflict($outcome);
        }

        return $outcome;
    }
}
