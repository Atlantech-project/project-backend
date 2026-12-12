<?php

namespace App\Modules\Berthing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Enums\AccessRefusalReason;
use App\Modules\Access\Services\AccessRefusal;
use App\Modules\Access\Services\TerminalScope;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Http\Requests\BerthingRequestDecisionRequest;
use App\Modules\Berthing\Http\Requests\BerthingRequestIndexRequest;
use App\Modules\Berthing\Http\Requests\ReasonedBerthingRequestDecisionRequest;
use App\Modules\Berthing\Http\Requests\ResubmitBerthingRequestRequest;
use App\Modules\Berthing\Http\Requests\StoreBerthingRequestRequest;
use App\Modules\Berthing\Http\Requests\UpdateBerthingRequestRequest;
use App\Modules\Berthing\Http\Resources\BerthingRequestCollection;
use App\Modules\Berthing\Http\Resources\BerthingRequestResource;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestDecisions;
use App\Modules\Berthing\Services\BerthingRequestService;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Berthing requests (FR-BR-01 to FR-BR-04), entered by Port Authority Staff: `ability:berthing-requests.manage`. Reads
 * (P3-G4, P-34, P-36) carry `ability:port-state.read`; a terminal-scoped role sees only its terminal's requests
 * (P2-F2 Q4) and gets 403 for another terminal's (P2-D1 Q2).
 */
class BerthingRequestController extends Controller
{
    /** What a listed or shown request carries: the P-34 columns and the P-36 summary. */
    private const array RELATIONS = ['vessel.vesselType', 'berthingRequestCargos', 'requestedTerminal', 'submittedBy'];

    /** One request also carries its timeline (P-36; lead, P3-G3 Q2). Customs approval answers with it too (P3-I7). */
    public const array DETAIL_RELATIONS = [...self::RELATIONS, 'berthingRequestStatusHistories.changedBy'];

    public function __construct(
        private readonly BerthingRequestService $berthingRequests,
        private readonly BerthingRequestDecisions $decisions,
        private readonly TerminalScope $terminalScope,
        private readonly AccessRefusal $refusal,
    ) {}

    /**
     * GET /api/v1/berthing-requests: a page, newest first; filters `status`, `terminal_id`, `vessel_id`,
     * `carrier_voyage_number`, `q`, `eta_from`, `eta_to`; 401, 403, 422.
     */
    public function index(BerthingRequestIndexRequest $request): BerthingRequestCollection
    {
        $filters = $request->validated();
        $user = $request->user();

        if (isset($filters['terminal_id'])) {
            $this->terminalScope->authorize($request, $user, (int) $filters['terminal_id']);
        }

        $query = BerthingRequest::query()->with(self::RELATIONS);
        $this->terminalScope->restrict($query, 'requested_terminal_id', $user);

        $query
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['terminal_id']), fn ($query) => $query->where('requested_terminal_id', $filters['terminal_id']))
            ->when(isset($filters['vessel_id']), fn ($query) => $query->where('vessel_id', $filters['vessel_id']))
            ->when(isset($filters['carrier_voyage_number']), fn ($query) => $query->where('carrier_voyage_number', strtoupper($filters['carrier_voyage_number'])))
            ->when(isset($filters['q']), function ($query) use ($filters) {
                $text = addcslashes($filters['q'], '\%_');

                return $query->whereHas('vessel', fn ($vessel) => $vessel->where(fn ($match) => $match
                    ->where('imo_number', 'like', $text.'%')
                    ->orWhere('name', 'like', '%'.$text.'%')));
            })
            ->when(isset($filters['eta_from']), fn ($query) => $query->where('requested_eta', '>=', ZonedDateTime::toUtc($filters['eta_from'])))
            ->when(isset($filters['eta_to']), fn ($query) => $query->where('requested_eta', '<=', ZonedDateTime::toUtc($filters['eta_to'])))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return new BerthingRequestCollection($request->page()->paginate($query));
    }

    /**
     * GET /api/v1/berthing-requests/{berthingRequest}: the request with its vessel, cargo and status history; 401, 403
     * (another terminal's request), 404.
     */
    public function show(Request $request, BerthingRequest $berthingRequest): BerthingRequestResource
    {
        $user = $request->user();

        if (! $user->accessScope()->canReachTerminal((int) $berthingRequest->requested_terminal_id)) {
            $this->refusal->refuse($request, $user, AccessRefusalReason::TerminalOutOfScope);
        }

        return $this->detail($berthingRequest);
    }

    /**
     * POST /api/v1/berthing-requests: 201 with the request, its vessel and cargo; 401, 403, 409 (open request), 422.
     */
    public function store(StoreBerthingRequestRequest $request): JsonResponse
    {
        $berthingRequest = $this->berthingRequests->create($request->validated(), $request->user(), $request->method().' '.$request->path());

        return (new BerthingRequestResource($berthingRequest))->response()->setStatusCode(201);
    }

    /**
     * PUT /api/v1/berthing-requests/{berthingRequest}: edit before approval; 409 (approved, stale, open request), 422.
     */
    public function update(UpdateBerthingRequestRequest $request, BerthingRequest $berthingRequest): BerthingRequestResource
    {
        $updated = $this->berthingRequests->update(
            $berthingRequest,
            $request->safe()->except('version'),
            $request->validated('version'),
            $request->user(),
            $this->route($request),
        );

        return $this->detail($updated);
    }

    /**
     * POST …/preliminary-approval: 409 unless `SUBMITTED`; 422 without the vessel's net tonnage and moulded depth.
     */
    public function approve(BerthingRequestDecisionRequest $request, BerthingRequest $berthingRequest): BerthingRequestResource
    {
        return $this->decide($request, $berthingRequest, BerthingRequestStatus::PreliminaryApproved);
    }

    /**
     * POST …/return: `NEEDS_REVISION` with a reason; 409, 422.
     */
    public function returnForRevision(ReasonedBerthingRequestDecisionRequest $request, BerthingRequest $berthingRequest): BerthingRequestResource
    {
        return $this->decide($request, $berthingRequest, BerthingRequestStatus::NeedsRevision, $request->validated('reason'));
    }

    /**
     * POST …/resubmit: back to `SUBMITTED`, by the creator only (403); 409, 422.
     */
    public function resubmit(ResubmitBerthingRequestRequest $request, BerthingRequest $berthingRequest): BerthingRequestResource
    {
        return $this->decide($request, $berthingRequest, BerthingRequestStatus::Submitted);
    }

    /**
     * POST …/reject: `REJECTED` with a reason; 409, 422.
     */
    public function reject(ReasonedBerthingRequestDecisionRequest $request, BerthingRequest $berthingRequest): BerthingRequestResource
    {
        return $this->decide($request, $berthingRequest, BerthingRequestStatus::Rejected, $request->validated('reason'));
    }

    /**
     * POST …/cancel: `CANCELLED` with a reason, only before preliminary approval; 409, 422.
     */
    public function cancel(ReasonedBerthingRequestDecisionRequest $request, BerthingRequest $berthingRequest): BerthingRequestResource
    {
        return $this->decide($request, $berthingRequest, BerthingRequestStatus::Cancelled, $request->validated('reason'));
    }

    private function decide(BerthingRequestDecisionRequest $request, BerthingRequest $berthingRequest, BerthingRequestStatus $to, ?string $reason = null): BerthingRequestResource
    {
        $moved = $this->decisions->decide($berthingRequest, $to, $request->validated('version'), $request->user(), $this->route($request), $reason);

        return $this->detail($moved);
    }

    private function detail(BerthingRequest $berthingRequest): BerthingRequestResource
    {
        return new BerthingRequestResource($berthingRequest->load(self::DETAIL_RELATIONS));
    }

    private function route(Request $request): string
    {
        return $request->method().' /'.$request->path();
    }
}
