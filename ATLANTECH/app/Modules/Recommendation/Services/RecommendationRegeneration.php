<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Regenerate a recommendation before a plan is confirmed (P4-K3, FR-RC-15, AIBD-003): a `MANUAL` trigger for the Part 2
 * inbox. The previous version stays current until the worker writes the new one and replaces it (CT-10 v1.3).
 */
class RecommendationRegeneration
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly RequestRecommendations $recommendations,
        private readonly Part2TriggerInbox $inbox,
    ) {}

    /**
     * One transaction: the checks under the request lock, then the trigger and its audit row. The solve is sent after the
     * commit, so there is no run to return. A refusal is audited after the rollback.
     *
     * @param  ?string  $version  Of the recommendation the user is looking at, null when there is none.
     * @param  ?string  $contextNote  For the logs of the solve only (CT-10).
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT for the status or a pending solve.
     */
    public function request(BerthingRequest $request, ?string $version, ?string $contextNote, User $actor, string $route): void
    {
        try {
            $this->audit->transaction(function () use ($request, $version, $contextNote, $actor): void {
                // First in the transaction: the plain reads below must see what was committed while this waited. Only the
                // request is locked: the completion router holds the run and then waits for the request (P4-K1 F1).
                $locked = BerthingRequest::query()->lockForUpdate()->findOrFail($request->id);
                $this->assertBeforeConfirmation($locked);

                $versions = $this->recommendations->versions($locked);
                $current = $this->recommendations->current($versions);
                $this->assertSameVersion($current, $version);
                $this->assertNoPendingSolve($locked, $versions);

                $this->inbox->submit(Part2Trigger::manual([$locked->id], $actor->id, $contextNote));
                $this->audit->record(AuditLogAction::Update, $locked->getTable(), $locked->id, $actor->id, null, [
                    'regeneration_requested' => true,
                    'recommendation_id' => $current?->id,
                ]);
            });
        } catch (ApiProblemException $refusal) {
            $reason = $refusal->messageKey === null ? 'stale_version' : Str::afterLast($refusal->messageKey, '.');
            $this->audit->rejectedAttempt($route, $refusal->errorCode, $reason, $actor->id, $actor->username, $request->getTable(), $request->id);

            throw $refusal;
        }
    }

    /**
     * Before the version check, so a confirmed plan always gets its own message.
     */
    private function assertBeforeConfirmation(BerthingRequest $request): void
    {
        if ($request->status === BerthingRequestStatus::PlanConfirmed) {
            throw ApiProblemException::conflict('errors.recommendations.plan_confirmed');
        }

        if (! in_array($request->status, [BerthingRequestStatus::EntryWindowConfirmed, BerthingRequestStatus::RecommendationGenerated], true)) {
            throw ApiProblemException::conflict('errors.berthing_requests.illegal_transition');
        }
    }

    /**
     * Without a lock: the worker may replace this version at any moment, and its own guarded update is the final check.
     */
    private function assertSameVersion(?Recommendation $current, ?string $version): void
    {
        $currentVersion = $current === null ? null : VersionToken::of($current);

        if ($currentVersion !== $version) {
            throw ApiProblemException::versionConflict(['id' => $current?->id, 'version' => $currentVersion]);
        }
    }

    /**
     * A second solve would replace the version that staff are about to receive. The trigger of a click is held first and
     * then becomes a run, so both are checked. Only one solve is active at a time (CT-10), so an active run that names
     * the request is its latest one.
     *
     * @param  Collection<int, Recommendation>  $versions
     */
    private function assertNoPendingSolve(BerthingRequest $request, Collection $versions): void
    {
        $isHeld = Part2HeldTrigger::query()->whereJsonContains('berthing_request_ids', $request->id)->exists();
        $latestRun = $this->recommendations->latestRun($request, $versions);

        if ($isHeld || in_array($latestRun?->status, [SolverRunStatus::Queued, SolverRunStatus::Running], true)) {
            throw ApiProblemException::conflict('errors.recommendations.regeneration_pending');
        }
    }
}
