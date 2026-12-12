<?php

namespace App\Modules\Recommendation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Http\Controllers\BerthingRequestController;
use App\Modules\Berthing\Http\Requests\BerthingRequestDecisionRequest;
use App\Modules\Berthing\Http\Resources\BerthingRequestResource;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Services\CustomsApproval;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/berthing-requests/{berthingRequest}/customs-approval (P3-I7, FR-EW-01, FR-EW-02), by Port Authority Staff:
 * `ability:berthing-requests.manage` and `version.token`. Answers 202: the request is `CUSTOMS_APPROVED` and its Part 1
 * run is QUEUED; the result arrives by SSE. 409 for a stale version or another status, 422 for an incomplete manifest.
 */
class CustomsApprovalController extends Controller
{
    public function __construct(private readonly CustomsApproval $customsApproval) {}

    public function __invoke(BerthingRequestDecisionRequest $request, BerthingRequest $berthingRequest): JsonResponse
    {
        $approved = $this->customsApproval->approve(
            $berthingRequest,
            $request->validated('version'),
            $request->user(),
            $request->method().' /'.$request->path(),
        );

        $run = $approved['run'];

        // `additional()` would wrap the request in `data` (resources are unwrapped here), so the run is added to the body.
        $body = (new BerthingRequestResource($approved['request']->load(BerthingRequestController::DETAIL_RELATIONS)))->resolve($request);
        $body['part1_run'] = ['id' => $run->id, 'status' => $run->status, 'queued_at' => $run->queued_at];

        return response()->json($body, 202);
    }
}
