<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\MasterData\Http\Requests\ReferenceListRequest;
use App\Modules\MasterData\Http\Resources\ConstraintTypeCollection;
use App\Modules\MasterData\Models\ConstraintType;

/**
 * The constraint types (seeded by CT-18, read-only) for the P-59 form (P2-F5). Each carries `has_active_port_wide`:
 * whether a port-wide constraint of the type is in force now. The AI workers stop with `CONFIGURATION_ERROR` when a
 * hard-limit type has none, so P-59 warns about every hard-limit type where it is false (AI Team reply, 2026-12-04).
 */
class ConstraintTypeController extends Controller
{
    /**
     * GET /api/v1/constraint-types: a page ordered by code; 401, 403, 422.
     */
    public function index(ReferenceListRequest $request): ConstraintTypeCollection
    {
        $now = now();
        $query = ConstraintType::query()
            ->withExists(['safetyConstraints as has_active_port_wide' => fn ($constraints) => $constraints
                ->whereNull('terminal_id')
                ->whereNull('berth_id')
                ->whereNull('vessel_type_id')
                ->whereNull('imdg_class')
                ->whereNull('equipment_category_id')
                ->where('active_from', '<=', $now)
                ->where(fn ($open) => $open->whereNull('active_to')->orWhere('active_to', '>', $now))])
            ->orderBy('code');

        return new ConstraintTypeCollection($request->page()->paginate($query));
    }
}
