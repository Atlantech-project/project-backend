<?php

namespace App\Modules\Baplie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Enums\AccessRefusalReason;
use App\Modules\Access\Enums\Role;
use App\Modules\Access\Services\AccessRefusal;
use App\Modules\Baplie\Http\Requests\ManifestContainerIndexRequest;
use App\Modules\Baplie\Http\Resources\ManifestContainerCollection;
use App\Modules\Baplie\Models\ContainerManifestEntry;
use App\Modules\Berthing\Models\BerthingRequest;

/**
 * The containers of a request's ACTIVE BAPLIE file (P3-H4, P-33). The manifest is commercially sensitive (NFR-SEC-7,
 * AIBD-024): only Port Authority Staff and the terminal the request is for may read it. Every other role, and a terminal
 * user of another terminal, gets 403 and no data. The route carries `ability:port-state.read`; the manifest rule is here.
 */
class BerthingRequestContainerController extends Controller
{
    public function __construct(private readonly AccessRefusal $refusal) {}

    /**
     * GET /api/v1/berthing-requests/{berthingRequest}/containers: a page of lines by bay, row and tier; filters `full_empty`
     * (`FULL`, `EMPTY`, `MISSING`) and `q` (container number prefix); no ACTIVE file gives an empty page; 401, 403, 404, 422.
     */
    public function index(ManifestContainerIndexRequest $request, BerthingRequest $berthingRequest): ManifestContainerCollection
    {
        $this->authorizeManifest($request, $berthingRequest);

        $filters = $request->validated();

        $query = ContainerManifestEntry::query()
            ->with('container.sizeType')
            ->ofActiveFileOf($berthingRequest->id)
            ->when(isset($filters['full_empty']), fn ($query) => $filters['full_empty'] === 'MISSING'
                ? $query->incomplete()
                : $query->where('full_empty', $filters['full_empty']))
            ->when(isset($filters['q']), fn ($query) => $query->whereHas('container', fn ($container) => $container
                ->where('container_number', 'like', addcslashes($filters['q'], '\%_').'%')))
            ->orderBy('stowage_bay')
            ->orderBy('stowage_row')
            ->orderBy('stowage_tier')
            ->orderBy('id');

        return new ManifestContainerCollection($request->page()->paginate($query));
    }

    private function authorizeManifest(ManifestContainerIndexRequest $request, BerthingRequest $berthingRequest): void
    {
        $user = $request->user();
        $scope = $user->accessScope();

        if ($scope->role === null) {
            $this->refusal->refuse($request, $user, AccessRefusalReason::NoActiveRole);
        }

        if ($scope->role !== Role::PortStaff && ! $scope->isTerminalScoped()) {
            $this->refusal->refuse($request, $user, AccessRefusalReason::RoleNotAllowed);
        }

        if (! $scope->canReachTerminal((int) $berthingRequest->requested_terminal_id)) {
            $this->refusal->refuse($request, $user, AccessRefusalReason::TerminalOutOfScope);
        }
    }
}
