<?php

namespace App\Modules\Recommendation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Http\Controllers\BerthingRequestController;
use App\Modules\Berthing\Http\Requests\BerthingRequestDecisionRequest;
use App\Modules\Berthing\Http\Resources\BerthingRequestResource;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Services\EntryWindowDecisions;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/berthing-requests/{berthingRequest}/recompute-windows (P4-J4, FR-EW-13), by Port Authority Staff:
 * `ability:entry-window.decide` and `version.token`. Answers 202 with the request and its queued Part 1 run; the result
 * arrives by SSE. Not allowed in READ_ONLY; the licence hook does not read that yet (P2-D5).
 */
class RecomputeEntryWindowsController extends Controller
{
    public function __invoke(
        BerthingRequestDecisionRequest $request,
        BerthingRequest $berthingRequest,
        EntryWindowDecisions $decisions,
    ): JsonResponse {
        $queued = $decisions->recompute(
            $berthingRequest,
            $request->validated('version'),
            $request->user(),
            $request->method().' /'.$request->path(),
        );

        $run = $queued['run'];

        // As customs approval: resources are unwrapped here, so the run is added to the body.
        $body = (new BerthingRequestResource($queued['request']->load(BerthingRequestController::DETAIL_RELATIONS)))->resolve($request);
        $body['part1_run'] = ['id' => $run->id, 'status' => $run->status, 'queued_at' => $run->queued_at];

        return response()->json($body, 202);
    }
}
