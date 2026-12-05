<?php

namespace App\Modules\Baplie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Baplie\Http\Requests\StoreBaplieFileRequest;
use App\Modules\Baplie\Http\Resources\BaplieFileResource;
use App\Modules\Baplie\Services\BaplieUploadService;
use Illuminate\Http\JsonResponse;

/**
 * BAPLIE files (FR-BQ-01 to FR-BQ-03), uploaded by Port Authority Staff: `ability:baplie.manage`.
 */
class BaplieFileController extends Controller
{
    public function __construct(private readonly BaplieUploadService $uploads) {}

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
}
