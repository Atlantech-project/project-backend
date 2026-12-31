<?php

namespace App\Modules\Recommendation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Http\Requests\RegenerateRecommendationRequest;
use App\Modules\Recommendation\Services\RecommendationRegeneration;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/berthing-requests/{berthingRequest}/recommendation/regenerate (P4-K3, FR-RC-15), by Port Authority Staff:
 * `ability:recommendations.review`. Answers 202 with no run id: the solve is sent after the commit, or later while another
 * one is active, and its result arrives by SSE. 409 for a confirmed plan, another status, a stale recommendation version
 * or a solve that is already pending.
 */
class RegenerateRecommendationController extends Controller
{
    public function __invoke(
        RegenerateRecommendationRequest $request,
        BerthingRequest $berthingRequest,
        RecommendationRegeneration $regeneration,
    ): JsonResponse {
        $regeneration->request(
            $berthingRequest,
            $request->validated('version'),
            $request->validated('context_note'),
            $request->user(),
            $request->method().' /'.$request->path(),
        );

        return response()->json(['accepted' => true], 202);
    }
}
