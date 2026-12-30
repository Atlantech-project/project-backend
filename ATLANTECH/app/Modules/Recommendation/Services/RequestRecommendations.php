<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Enums\RecommendationPurpose;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\RecommendationReview;
use App\Modules\Recommendation\Models\SolverRun;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a berthing request has of Part 2 (P4-K2, CT-20): its recommendation versions, the current one, the latest solve
 * that included it, and who viewed which version (FR-RC-12). P4-L1 confirms only the current, reviewed version.
 */
class RequestRecommendations
{
    /** A version in one of these states can still be the current one; the same states hold `uq_rec_active`. */
    public const array CURRENT_STATUSES = [
        RecommendationStatus::PendingReview,
        RecommendationStatus::ModifiedByStaff,
        RecommendationStatus::Confirmed,
    ];

    /**
     * @return Collection<int, Recommendation> Oldest first: the position of a row plus one is its `version_no`.
     */
    public function versions(BerthingRequest $berthingRequest): Collection
    {
        return Recommendation::query()
            ->where('berthing_request_id', $berthingRequest->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * The newest version that can still be acted on, or the newest version when there is none. A `DELAY_REPLAN` proposal
     * does not replace the confirmed version until it is confirmed itself (CT-10); it is read by its `version_no`.
     *
     * @param  Collection<int, Recommendation>  $versions
     */
    public function current(Collection $versions): ?Recommendation
    {
        return $versions->last(fn (Recommendation $version): bool => in_array($version->status, self::CURRENT_STATUSES, true)
                && ($version->purpose !== RecommendationPurpose::DelayReplan || $version->status === RecommendationStatus::Confirmed))
            ?? $versions->last();
    }

    /**
     * `solver_runs` has no request id, and a queued or failed run has no row per request, so the link is the job the
     * Backend stored for the run (`ai_job_dispatches`).
     *
     * @param  Collection<int, Recommendation>  $versions
     */
    public function latestRun(BerthingRequest $berthingRequest, Collection $versions): ?SolverRun
    {
        $dispatchedRunId = AiJobDispatch::query()
            ->where('job_type', RunJobType::Part2Solve)
            ->whereRaw("JSON_CONTAINS(JSON_EXTRACT(payload, '$.triggers[*].berthing_request_ids[*]'), ?)", [(string) $berthingRequest->id])
            ->max('run_id');

        $runId = max((int) $dispatchedRunId, (int) $versions->max('solver_run_id'));

        return $runId === 0 ? null : SolverRun::query()->find($runId);
    }

    /**
     * `viewed_at` has second precision and is part of the key, so a second read within the same second adds nothing.
     */
    public function recordReview(Recommendation $recommendation, User $viewer): void
    {
        RecommendationReview::query()->insertOrIgnore([
            'recommendation_id' => $recommendation->id,
            'user_id' => $viewer->id,
            'viewed_at' => now(),
        ]);
    }
}
