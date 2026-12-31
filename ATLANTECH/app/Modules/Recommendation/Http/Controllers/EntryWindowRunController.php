<?php

namespace App\Modules\Recommendation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Http\Controllers\BerthingRequestController;
use App\Modules\Berthing\Http\Requests\BerthingRequestDecisionRequest;
use App\Modules\Berthing\Http\Resources\BerthingRequestResource;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Http\Requests\ReasonedEntryWindowDecisionRequest;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Recommendation\Services\EntryWindowDecisions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The decisions that start a new Part 1 run (P4-J4), by Port Authority Staff: `ability:entry-window.decide` and
 * `version.token`. Both answer 202 with the request and its queued run; the result arrives by SSE. Not allowed in
 * READ_ONLY; the licence hook does not read that yet (P2-D5).
 */
class EntryWindowRunController extends Controller
{
    public function __construct(private readonly EntryWindowDecisions $decisions) {}

    /**
     * POST /api/v1/berthing-requests/{berthingRequest}/recompute-windows (FR-EW-13).
     */
    public function recompute(BerthingRequestDecisionRequest $request, BerthingRequest $berthingRequest): JsonResponse
    {
        return $this->accepted($request, $this->decisions->recompute(
            $berthingRequest,
            $request->validated('version'),
            $request->user(),
            $request->method().' /'.$request->path(),
        ));
    }

    /**
     * POST /api/v1/berthing-requests/{berthingRequest}/reopen-window (FR-EW-14).
     */
    public function reopen(ReasonedEntryWindowDecisionRequest $request, BerthingRequest $berthingRequest): JsonResponse
    {
        return $this->accepted($request, $this->decisions->reopen(
            $berthingRequest,
            $request->validated('version'),
            $request->validated('reason'),
            $request->user(),
            $request->method().' /'.$request->path(),
        ));
    }

    /**
     * The body of customs approval: resources are unwrapped here, so the run is added to the request.
     *
     * @param  array{request: BerthingRequest, run: Part1Run}  $queued
     */
    private function accepted(Request $request, array $queued): JsonResponse
    {
        $run = $queued['run'];
        $body = (new BerthingRequestResource($queued['request']->load(BerthingRequestController::DETAIL_RELATIONS)))->resolve($request);
        $body['part1_run'] = ['id' => $run->id, 'status' => $run->status, 'queued_at' => $run->queued_at];

        return response()->json($body, 202);
    }
}
