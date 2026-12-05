<?php

namespace App\Modules\Baplie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Baplie\Http\Requests\StoreBaplieFileRequest;
use App\Modules\Baplie\Http\Resources\BaplieFileResource;
use App\Modules\Baplie\Services\BaplieRequestMatcher;
use App\Modules\Baplie\Services\BaplieUploadService;
use Illuminate\Http\JsonResponse;

/**
 * BAPLIE files (FR-BQ-01 to FR-BQ-03), uploaded by Port Authority Staff: `ability:baplie.manage`.
 */
class BaplieFileController extends Controller
{
    public function __construct(
        private readonly BaplieUploadService $uploads,
        private readonly BaplieRequestMatcher $matcher,
    ) {}

    /**
     * POST /api/v1/baplie-files: 201 with the file; 401, 403, 409 (duplicate file, parse pending), 422 (also when no
     * request is sent and the file does not match exactly one).
     */
    public function store(StoreBaplieFileRequest $request): JsonResponse
    {
        $berthingRequestId = $request->filled('berthing_request_id')
            ? $request->integer('berthing_request_id')
            : $this->matcher->requestFor($request->file('file'));

        $baplieFile = $this->uploads->upload(
            $request->file('file'),
            $berthingRequestId,
            $request->user(),
            $request->method().' '.$request->path(),
        );

        return (new BaplieFileResource($baplieFile))->response()->setStatusCode(201);
    }
}
