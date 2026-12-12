<?php

namespace App\Modules\Baplie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Baplie\Enums\BaplieParseIssueSeverity;
use App\Modules\Baplie\Http\Requests\BaplieFileIndexRequest;
use App\Modules\Baplie\Http\Requests\BaplieIssueIndexRequest;
use App\Modules\Baplie\Http\Requests\StoreBaplieFileRequest;
use App\Modules\Baplie\Http\Requests\WithdrawBaplieFileRequest;
use App\Modules\Baplie\Http\Resources\BaplieFileCollection;
use App\Modules\Baplie\Http\Resources\BaplieFileResource;
use App\Modules\Baplie\Http\Resources\BaplieParseIssueCollection;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Services\BaplieRequestMatcher;
use App\Modules\Baplie\Services\BaplieUploadService;
use App\Modules\Baplie\Services\BaplieWithdrawService;
use App\Modules\Baplie\Support\BaplieHeader;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * BAPLIE files (FR-BQ-01 to FR-BQ-03, FR-BQ-09, FR-BQ-10, FR-BQ-12), handled by Port Authority Staff: `ability:baplie.manage`.
 * The reads (P3-H4, P-31) are for staff only, so a terminal user gets 403 for every file and every diagnostic.
 */
class BaplieFileController extends Controller
{
    /** What P-31 shows of a file besides its own columns (P3-H4). */
    private const array DETAIL_RELATIONS = ['uploadedBy', 'vessel', 'latestParseRun'];

    public function __construct(
        private readonly BaplieUploadService $uploads,
        private readonly BaplieWithdrawService $withdrawals,
        private readonly BaplieRequestMatcher $matcher,
    ) {}

    /**
     * GET /api/v1/baplie-files: a page, newest upload first; filters `berthing_request_id`, `vessel_id`, `status`,
     * `parse_status`; 401, 403, 422.
     */
    public function index(BaplieFileIndexRequest $request): BaplieFileCollection
    {
        $filters = $request->validated();

        $query = $this->withDetail(BaplieFile::query())
            ->when(isset($filters['berthing_request_id']), fn ($query) => $query->where('berthing_request_id', $filters['berthing_request_id']))
            ->when(isset($filters['vessel_id']), fn ($query) => $query->where('vessel_id', $filters['vessel_id']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['parse_status']), fn ($query) => $query->where('parse_status', $filters['parse_status']))
            ->orderByDesc('uploaded_at')
            ->orderByDesc('id');

        return new BaplieFileCollection($request->page()->paginate($query));
    }

    /**
     * GET /api/v1/baplie-files/{baplieFile}: the file with its uploader, vessel, latest parse run and issue counts;
     * 401, 403, 404.
     */
    public function show(BaplieFile $baplieFile): BaplieFileResource
    {
        return new BaplieFileResource($baplieFile->load(self::DETAIL_RELATIONS)->loadCount(self::issueCounts()));
    }

    /**
     * GET /api/v1/baplie-files/{baplieFile}/issues: a page of the file's issues, errors first; filter `severity`;
     * 401, 403, 404, 422.
     */
    public function issues(BaplieIssueIndexRequest $request, BaplieFile $baplieFile): BaplieParseIssueCollection
    {
        $query = $baplieFile->baplieParseIssues()
            ->when($request->validated('severity'), fn ($query, string $severity) => $query->where('severity', $severity))
            ->orderBy('severity')
            ->orderBy('id');

        return new BaplieParseIssueCollection($request->page()->paginate($query));
    }

    /**
     * POST /api/v1/baplie-files: 201 with the file; 401, 403, 409 (duplicate file, parse pending), 422. Without
     * `berthing_request_id` the file header chooses the request (P3-H2); no match or several is 422 and nothing is stored.
     */
    public function store(StoreBaplieFileRequest $request): JsonResponse
    {
        $file = $request->file('file');
        $berthingRequestId = $request->filled('berthing_request_id')
            ? $request->integer('berthing_request_id')
            : $this->matcher->match(BaplieHeader::read($file->getRealPath()));

        $baplieFile = $this->uploads->upload(
            $file,
            $berthingRequestId,
            $request->user(),
            $request->method().' '.$request->path(),
        );

        return (new BaplieFileResource($baplieFile))->response()->setStatusCode(201);
    }

    /**
     * What P-31 shows of a file: who uploaded it, its vessel, the newest parse run and how many errors and warnings it has.
     *
     * @param  Builder<BaplieFile>  $query
     * @return Builder<BaplieFile>
     */
    private function withDetail(Builder $query): Builder
    {
        return $query->with(self::DETAIL_RELATIONS)->withCount(self::issueCounts());
    }

    /**
     * The number of errors and warnings of a file, read by `issue_counts` in the resource.
     *
     * @return array<string, Closure>
     */
    private static function issueCounts(): array
    {
        return [
            'baplieParseIssues as error_issues_count' => fn ($issues) => $issues->where('severity', BaplieParseIssueSeverity::Error),
            'baplieParseIssues as warning_issues_count' => fn ($issues) => $issues->where('severity', BaplieParseIssueSeverity::Warning),
        ];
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
