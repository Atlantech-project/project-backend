<?php

namespace App\Modules\Execution\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Http\Controllers\BerthingRequestController;
use App\Modules\Berthing\Http\Requests\BerthingRequestDecisionRequest;
use App\Modules\Berthing\Http\Resources\BerthingRequestResource;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Execution\Services\VesselDeparture;

/**
 * POST /api/v1/berthing-requests/{berthingRequest}/departure: Port Staff record that the vessel left, which completes
 * the plan and the request; 401, 403, 404, 409, 422.
 */
class DepartureController extends Controller
{
    public function __construct(private readonly VesselDeparture $departure) {}

    public function __invoke(BerthingRequestDecisionRequest $request, BerthingRequest $berthingRequest): BerthingRequestResource
    {
        $completed = $this->departure->record($berthingRequest, $request->validated('version'), $request->user(), 'POST /api/v1/berthing-requests/'.$berthingRequest->id.'/departure');

        return new BerthingRequestResource($completed->load(BerthingRequestController::DETAIL_RELATIONS));
    }
}
