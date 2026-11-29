<?php

namespace App\Modules\Berthing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Http\Requests\StoreBerthingRequestRequest;
use App\Modules\Berthing\Http\Resources\BerthingRequestResource;
use App\Modules\Berthing\Services\BerthingRequestService;
use Illuminate\Http\JsonResponse;

/**
 * Berthing requests (FR-BR-01 to FR-BR-04), entered by Port Authority Staff: `ability:berthing-requests.manage`.
 */
class BerthingRequestController extends Controller
{
    public function __construct(private readonly BerthingRequestService $berthingRequests) {}

    /**
     * POST /api/v1/berthing-requests: 201 with the request, its vessel and cargo; 401, 403, 409 (open request), 422.
     */
    public function store(StoreBerthingRequestRequest $request): JsonResponse
    {
        $berthingRequest = $this->berthingRequests->create($request->validated(), $request->user(), $request->method().' '.$request->path());

        return (new BerthingRequestResource($berthingRequest))->response()->setStatusCode(201);
    }
}
