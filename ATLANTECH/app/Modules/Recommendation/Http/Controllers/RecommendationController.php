<?php

namespace App\Modules\Recommendation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Http\Requests\RecommendationShowRequest;
use App\Modules\Recommendation\Http\Resources\RecommendationResource;
use App\Modules\Recommendation\Services\RequestRecommendations;

/**
 * GET /api/v1/berthing-requests/{berthingRequest}/recommendation (P4-K2, FR-RC-10, FR-RC-12), by Port Authority Staff:
 * `ability:recommendations.review`. Returning a version records that this user viewed it. 404 when the request was never
 * solved.
 */
class RecommendationController extends Controller
{
    public function __invoke(
        RecommendationShowRequest $request,
        BerthingRequest $berthingRequest,
        RequestRecommendations $recommendations,
    ): RecommendationResource {
        $versions = $recommendations->versions($berthingRequest);
        $run = $recommendations->latestRun($berthingRequest, $versions);
        abort_if($run === null, 404);

        $versionNo = $request->versionNo();
        $recommendation = $versionNo === null ? $recommendations->current($versions) : $versions->get($versionNo - 1);
        abort_if($versionNo !== null && $recommendation === null, 404);

        if ($recommendation !== null) {
            $recommendation->load(RecommendationResource::RELATIONS);
            $recommendations->recordReview($recommendation, $request->user());
        }

        return new RecommendationResource($run, $berthingRequest->id, $recommendation, $versions);
    }
}
