<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The staff decisions on the entry windows of a berthing request, other than confirming one (P4-J4, SM-4).
 */
class EntryWindowDecisions
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly Part1RunQueue $part1Runs,
        private readonly SolverRunQueue $solverRuns,
        private readonly RequestRecommendations $recommendations,
        private readonly BerthingRequestTransitions $transitions,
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
        $outcome = $this->audit->transaction(function () use ($request, $version, $actor): array|string {
            // The vessel first, as every write of a request (BerthingRequestDecisions).
            Vessel::query()->sharedLock()->findOrFail($request->vessel_id);
            $locked = VersionToken::lockAndAssert($request, $version);

            if ($locked->status !== BerthingRequestStatus::CustomsApproved) {
                return 'errors.berthing_requests.illegal_transition';
            }

            return ['request' => $locked, 'run' => $this->part1Runs->queue($locked, Part1RunReason::Recompute, $actor)];
        });

        return is_string($outcome) ? $this->refuse($outcome, $request, $actor, $route) : $outcome;
    }

    /**
     * Reopen the entry window while no plan is confirmed (FR-EW-14, SM-4): the request goes back to `CUSTOMS_APPROVED`
     * with a new Part 1 run, the confirmed proposal becomes `REPLACED` and the recommendation made for it `INVALIDATED`.
     * One transaction; a refusal is audited after the rollback.
     *
     * Refused while a solve of this request is QUEUED or RUNNING: its result would be a plan for the old window. A
     * trigger that is only held is dropped by `Part2TriggerInbox`.
     *
     * @param  string  $version  Of the request.
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     * @return array{request: BerthingRequest, run: Part1Run}
     *
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT for the status, a confirmed plan or an active solve.
     */
    public function reopen(BerthingRequest $request, string $version, string $reason, User $actor, string $route): array
    {
        $outcome = $this->audit->transaction(function () use ($request, $version, $reason, $actor, $route): array|string {
            // Before the request: no solve can be queued between the check below and the commit.
            $this->solverRuns->lock();
            Vessel::query()->sharedLock()->findOrFail($request->vessel_id);
            $locked = VersionToken::lockAndAssert($request, $version);

            $refusal = $this->reopenRefusal($locked);

            if ($refusal !== null) {
                return $refusal;
            }

            $run = null;
            $reopened = $this->transitions->transition(
                $locked,
                BerthingRequestStatus::CustomsApproved,
                $actor,
                $route,
                $reason,
                function (BerthingRequest $moved) use ($actor, &$run): void {
                    $this->releaseConfirmedWindow($moved, $actor);
                    $this->invalidateRecommendations($moved, $actor);
                    $run = $this->part1Runs->queue($moved, Part1RunReason::Reopen, $actor);
                },
            );

            return ['request' => $reopened, 'run' => $run];
        });

        return is_string($outcome) ? $this->refuse($outcome, $request, $actor, $route) : $outcome;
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

        return is_string($outcome) ? $this->refuse($outcome, $proposal, $actor, $route) : $outcome;
    }

    /**
     * The message key of the rule that forbids a reopen, or null. The plan is read by table: this module may not use Plan.
     */
    private function reopenRefusal(BerthingRequest $request): ?string
    {
        $hasConfirmedPlan = DB::table('operational_plans')->where('berthing_request_id', $request->id)->where('status', 'CONFIRMED')->exists();

        if ($request->status === BerthingRequestStatus::PlanConfirmed || $hasConfirmedPlan) {
            return 'errors.entry_windows.plan_confirmed';
        }

        if (! in_array($request->status, [BerthingRequestStatus::EntryWindowConfirmed, BerthingRequestStatus::RecommendationGenerated], true)) {
            return 'errors.berthing_requests.illegal_transition';
        }

        // Only one solve is active at a time (CT-10), so an active run that names the request is its latest one.
        $latestSolve = $this->recommendations->latestRun($request, $this->recommendations->versions($request));

        return in_array($latestSolve?->status, [SolverRunStatus::Queued, SolverRunStatus::Running], true)
            ? 'errors.entry_windows.solve_running'
            : null;
    }

    /**
     * Here and not when the new run ends: if that run fails, `confirmed_key` would block the next confirmation.
     */
    private function releaseConfirmedWindow(BerthingRequest $request, User $actor): void
    {
        $confirmed = EntryWindowProposal::query()
            ->where('berthing_request_id', $request->id)
            ->where('status', EntryWindowProposalStatus::Confirmed)
            ->lockForUpdate()
            ->first();

        if ($confirmed !== null) {
            $confirmed->update(['status' => EntryWindowProposalStatus::Replaced]);
            $this->audit->recordUpdated($confirmed, $actor->id);
        }
    }

    /**
     * Not `REPLACED`: the completion of the next solve would audit it as replaced by the new version (P4-K1 N1).
     */
    private function invalidateRecommendations(BerthingRequest $request, User $actor): void
    {
        $versions = Recommendation::query()
            ->where('berthing_request_id', $request->id)
            ->whereIn('status', RequestRecommendations::CURRENT_STATUSES)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($versions as $version) {
            $version->forceFill(['status' => RecommendationStatus::Invalidated])->save();
            $this->audit->recordUpdated($version, $actor->id);
        }
    }

    /**
     * Audit a refusal, after the rollback of its transaction, and answer 409 CONFLICT.
     *
     * @throws ApiProblemException Always.
     */
    private function refuse(string $messageKey, Model $record, User $actor, string $route): never
    {
        $this->audit->rejectedAttempt($route, ErrorCode::Conflict, Str::afterLast($messageKey, '.'), $actor->id, $actor->username, $record->getTable(), $record->getKey());

        throw ApiProblemException::conflict($messageKey);
    }
}
