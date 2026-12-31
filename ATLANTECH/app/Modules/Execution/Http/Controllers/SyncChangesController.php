<?php

namespace App\Modules\Execution\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Execution\Http\Requests\SyncChangesRequest;
use App\Modules\Execution\Services\MyChanges;
use App\Modules\Execution\Services\SyncToken;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/sync/changes (P5-O1, CT-07 section 4): `ability:tasks.own.read`, so only the field roles. 422 for a
 * `since` this server cannot read: the app calls again without it.
 */
class SyncChangesController extends Controller
{
    public function __construct(private readonly MyChanges $changes) {}

    public function __invoke(SyncChangesRequest $request): JsonResponse
    {
        $now = CarbonImmutable::now();

        return response()->json([
            ...$this->changes->for($request->user(), $request->since(), $now),
            'sync_token' => SyncToken::issue($now),
        ]);
    }
}
