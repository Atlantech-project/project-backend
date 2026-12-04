<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Enums\AccessRefusalReason;
use App\Modules\Access\Services\AccessRefusal;
use App\Modules\Access\Services\TerminalScope;
use App\Modules\MasterData\Enums\SafetyConstraintState;
use App\Modules\MasterData\Http\Requests\CloseSafetyConstraintRequest;
use App\Modules\MasterData\Http\Requests\SafetyConstraintIndexRequest;
use App\Modules\MasterData\Http\Requests\StoreSafetyConstraintRequest;
use App\Modules\MasterData\Http\Requests\UpdateSafetyConstraintRequest;
use App\Modules\MasterData\Http\Resources\SafetyConstraintCollection;
use App\Modules\MasterData\Http\Resources\SafetyConstraintResource;
use App\Modules\MasterData\Models\SafetyConstraint;
use App\Modules\MasterData\Services\SafetyConstraintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Safety constraints (P2-F5, FR-MD-14, P-59). Reads carry `ability:port-state.read`, writes
 * `ability:safety-constraints.manage` (the Marine Safety Officer, port-wide). A terminal-scoped reader sees the
 * port-wide constraints and those of their terminals.
 */
class SafetyConstraintController extends Controller
{
    public function __construct(
        private readonly SafetyConstraintService $constraints,
        private readonly TerminalScope $terminalScope,
        private readonly AccessRefusal $refusal,
    ) {}

    /**
     * GET /api/v1/safety-constraints: a page ordered by type and start; 401, 403, 422.
     */
    public function index(SafetyConstraintIndexRequest $request): SafetyConstraintCollection
    {
        $filters = $request->validated();
        $user = $request->user();
        $scope = $user->accessScope();
        $now = now();

        if (isset($filters['terminal_id'])) {
            $this->terminalScope->authorize($request, $user, (int) $filters['terminal_id']);
        }

        $query = SafetyConstraint::query()
            ->with('constraintType')
            ->when($scope->isTerminalScoped(), fn ($query) => $query->where(fn ($visible) => $visible->whereNull('terminal_id')->orWhereIn('terminal_id', $scope->terminalIds)))
            ->when(isset($filters['constraint_type_id']), fn ($query) => $query->where('constraint_type_id', $filters['constraint_type_id']))
            ->when(isset($filters['terminal_id']), fn ($query) => $query->where('terminal_id', $filters['terminal_id']))
            ->when(isset($filters['berth_id']), fn ($query) => $query->where('berth_id', $filters['berth_id']))
            ->when(isset($filters['state']), fn ($query) => match (SafetyConstraintState::from($filters['state'])) {
                SafetyConstraintState::Upcoming => $query->where('active_from', '>', $now),
                SafetyConstraintState::Expired => $query->where('active_to', '<=', $now),
                SafetyConstraintState::Active => $query->where('active_from', '<=', $now)->where(fn ($open) => $open->whereNull('active_to')->orWhere('active_to', '>', $now)),
            })
            ->orderBy('constraint_type_id')
            ->orderBy('active_from')
            ->orderBy('id');

        return new SafetyConstraintCollection($request->page()->paginate($query));
    }

    /**
     * GET /api/v1/safety-constraints/{safetyConstraint}: 401, 403 (another terminal's constraint), 404.
     */
    public function show(Request $request, SafetyConstraint $safetyConstraint): SafetyConstraintResource
    {
        $user = $request->user();
        $scope = $user->accessScope();

        if ($scope->isTerminalScoped() && $safetyConstraint->terminal_id !== null && ! in_array($safetyConstraint->terminal_id, $scope->terminalIds, true)) {
            $this->refusal->refuse($request, $user, AccessRefusalReason::TerminalOutOfScope);
        }

        return new SafetyConstraintResource($safetyConstraint->load('constraintType'));
    }

    /**
     * POST /api/v1/safety-constraints: 201; 401, 403, 422 (overlap, berth not in the terminal, inactive terminal), 423.
     */
    public function store(StoreSafetyConstraintRequest $request): JsonResponse
    {
        $constraint = $this->constraints->create($request->validated(), $request->user()->id);

        return (new SafetyConstraintResource($constraint->load('constraintType')))->response()->setStatusCode(201);
    }

    /**
     * PUT /api/v1/safety-constraints/{safetyConstraint}: 409 VERSION_CONFLICT or CONFLICT (expired); 422.
     */
    public function update(UpdateSafetyConstraintRequest $request, SafetyConstraint $safetyConstraint): SafetyConstraintResource
    {
        $data = $request->safe()->except('version');
        $updated = $this->constraints->update($safetyConstraint, $data, $request->validated('version'), $request->user(), $this->route($request));

        return new SafetyConstraintResource($updated->load('constraintType'));
    }

    /**
     * POST /api/v1/safety-constraints/{safetyConstraint}/close: ends an ACTIVE constraint; 409 VERSION_CONFLICT or
     * CONFLICT (not in force); 422.
     */
    public function close(CloseSafetyConstraintRequest $request, SafetyConstraint $safetyConstraint): SafetyConstraintResource
    {
        $closed = $this->constraints->close($safetyConstraint, $request->validated('active_to'), $request->validated('version'), $request->user(), $this->route($request));

        return new SafetyConstraintResource($closed->load('constraintType'));
    }

    private function route(Request $request): string
    {
        return $request->method().' /'.$request->path();
    }
}
