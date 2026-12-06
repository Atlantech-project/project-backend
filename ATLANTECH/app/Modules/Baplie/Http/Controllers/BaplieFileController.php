<?php

namespace App\Modules\Baplie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Baplie\Http\Requests\StoreBaplieFileRequest;
use App\Modules\Baplie\Http\Requests\WithdrawBaplieFileRequest;
use App\Modules\Baplie\Http\Resources\BaplieFileResource;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Services\BaplieUploadService;
use App\Modules\Baplie\Services\BaplieWithdrawService;
use Illuminate\Http\JsonResponse;

/**
 * BAPLIE files (FR-BQ-01 to FR-BQ-03, FR-BQ-12), uploaded and withdrawn by Port Authority Staff: `ability:baplie.manage`.
 */
class BaplieFileController extends Controller
{
    public function __construct(
        private readonly BaplieUploadService $uploads,
        private readonly BaplieWithdrawService $withdrawals,
    ) {}

    /**
     * POST /api/v1/baplie-files: 201 with the file; 401, 403, 409 (duplicate file, parse pending), 422.
     */
    public function store(StoreBaplieFileRequest $request): JsonResponse
    {
        $baplieFile = $this->uploads->upload(
            $request->file('file'),
            $request->integer('berthing_request_id'),
            $request->user(),
            $request->method().' '.$request->path(),
        );

        return (new BaplieFileResource($baplieFile))->response()->setStatusCode(201);
    }

    /**
     * POST /api/v1/baplie-files/{baplieFile}/withdraw: 200 with the file; 401, 403, 404, 409 (stale version, used by a
     * confirmed plan), 422 (already withdrawn).
     */
    public function withdraw(WithdrawBaplieFileRequest $request, BaplieFile $baplieFile): BaplieFileResource
    {
        return new BaplieFileResource($this->withdrawals->withdraw(
            $baplieFile,
            $request->validated('version'),
            $request->user(),
            $request->method().' '.$request->path(),
        ));
    }
}
