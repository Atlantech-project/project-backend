<?php

namespace App\Modules\Recommendation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Http\Resources\Part1ResultResource;
use App\Modules\Recommendation\Models\Part1Run;

/**
 * GET /api/v1/berthing-requests/{berthingRequest}/part1-result (P4-J1, FR-EW-07, FR-EW-09), by Port Authority Staff:
 * `ability:entry-window.decide`. The latest run of the request, whatever its state; 404 when the request has none.
 */
class Part1ResultController extends Controller
{
    public function __invoke(BerthingRequest $berthingRequest): Part1ResultResource
    {
        $run = Part1Run::query()
            ->where('berthing_request_id', $berthingRequest->id)
            ->with(Part1ResultResource::RELATIONS)
            ->orderByDesc('id')
            ->firstOrFail();

        return new Part1ResultResource($run);
    }
}
