<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Str;

/**
 * Staff confirm one entry window (P4-J3, FR-EW-10, FR-EW-11, SM-4): the proposal becomes `CONFIRMED`, the request
 * `ENTRY_WINDOW_CONFIRMED`, and a `NEW_REQUEST` trigger goes to the Part 2 inbox (CT-10).
 */
class EntryWindowConfirmation
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly BerthingRequestTransitions $transitions,
        private readonly ForecastStillUsable $forecast,
        private readonly Part2TriggerInbox $inbox,
    ) {}

    /**
     * One transaction: the locks and checks, then the move with its history and audit rows, the proposal and the trigger.
     * The solve is sent after the commit. A refusal is audited after the rollback; a stale version by `version.token`.
     *
     * @param  string  $version  Of the proposal the user is looking at.
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT with the reason.
     */
    public function confirm(EntryWindowProposal $proposal, int $windowId, string $version, User $actor, string $route): BerthingRequest
    {
        $request = $proposal->berthingRequest;

        try {
            return $this->audit->transaction(function () use ($request, $proposal, $windowId, $version, $actor, $route): BerthingRequest {
                // The vessel, then the request, then the proposal: the order of every write of a request.
                Vessel::query()->sharedLock()->findOrFail($request->vessel_id);
                $lockedRequest = BerthingRequest::query()->lockForUpdate()->findOrFail($request->id);
                $lockedProposal = VersionToken::lockAndAssert($proposal, $version);
                $window = FeasibleWindow::query()->findOrFail($windowId);

                $this->assertConfirmable($lockedRequest, $lockedProposal, $window);

                return $this->transitions->transition(
                    $lockedRequest,
                    BerthingRequestStatus::EntryWindowConfirmed,
                    $actor,
                    $route,
                    alsoInTransaction: function (BerthingRequest $moved) use ($lockedProposal, $window, $actor): void {
                        $lockedProposal->update([
                            'status' => EntryWindowProposalStatus::Confirmed,
                            'confirmed_window_id' => $window->id,
                            'confirmed_by' => $actor->id,
                            'confirmed_at' => now(),
                        ]);
                        $this->audit->recordUpdated($lockedProposal, $actor->id);

                        $this->inbox->submit(Part2Trigger::newRequest([$moved->id]));
                    },
                );
            });
        } catch (ApiProblemException $refusal) {
            if ($refusal->errorCode === ErrorCode::Conflict) {
                $this->audit->rejectedAttempt($route, $refusal->errorCode, Str::afterLast((string) $refusal->messageKey, '.'), $actor->id, $actor->username, $proposal->getTable(), $proposal->id);
            }

            throw $refusal;
        }
    }

    /**
     * @throws ApiProblemException 409 CONFLICT.
     */
    private function assertConfirmable(BerthingRequest $request, EntryWindowProposal $proposal, FeasibleWindow $window): void
    {
        // Not `canMoveTo()`: SM-4 also leads here from `PLAN_CANCELLED`, which keeps its window.
        if ($request->status !== BerthingRequestStatus::CustomsApproved) {
            throw ApiProblemException::conflict('errors.berthing_requests.illegal_transition');
        }

        // The latest run whatever its state: after a failed or running one, the older proposal is not the result.
        $latestProposalId = Part1Run::query()
            ->where('berthing_request_id', $request->id)
            ->orderByDesc('id')
            ->value('entry_window_proposal_id');

        if ($latestProposalId !== $proposal->id || $window->proposal_id !== $proposal->id) {
            throw ApiProblemException::conflict('errors.entry_windows.not_latest_result');
        }

        if ($proposal->status !== EntryWindowProposalStatus::Proposed) {
            throw ApiProblemException::conflict('errors.entry_windows.not_open');
        }

        if ($window->window_end->lte(now())) {
            throw ApiProblemException::conflict('errors.entry_windows.window_passed');
        }

        if (! $this->forecast->for($proposal, $window)) {
            throw ApiProblemException::conflict('errors.entry_windows.forecast_outdated');
        }
    }
}
