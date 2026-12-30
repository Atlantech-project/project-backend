<?php

namespace App\Modules\Plan\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Plan\Http\Requests\ConfirmPlanRequest;
use App\Modules\Plan\Http\Resources\OperationalPlanResource;
use App\Modules\Plan\Services\PlanConfirmation;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/berthing-requests/{berthingRequest}/recommendation/confirm (P4-L1, FR-PL-01, FR-PL-02), by Port Authority
 * Staff: `ability:plans.confirm`. Answers 200 with the plan. 409 for a stale or unreviewed version, a request that does not
 * wait for a confirmation, or a berth, tug or pilot that was taken meanwhile.
 */
class ConfirmPlanController extends Controller
{
    public function __invoke(ConfirmPlanRequest $request, BerthingRequest $berthingRequest, PlanConfirmation $confirmation): JsonResponse
    {
        $plan = $confirmation->confirm(
            $berthingRequest,
            $request->validated('version'),
            (int) $request->validated('recommendation_option_id'),
            $request->user(),
            $request->method().' /'.$request->path(),
        );

        // A resource of a new model answers 201; the sequence says 200 (SEQ-2.14).
        return (new OperationalPlanResource($plan))->response()->setStatusCode(200);
    }
}
