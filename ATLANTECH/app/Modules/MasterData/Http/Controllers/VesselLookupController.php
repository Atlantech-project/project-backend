<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\MasterData\Http\Requests\ReferenceListRequest;
use App\Modules\MasterData\Http\Requests\VesselIndexRequest;
use App\Modules\MasterData\Http\Resources\CargoTypeCollection;
use App\Modules\MasterData\Http\Resources\VesselCollection;
use App\Modules\MasterData\Http\Resources\VesselTypeCollection;
use App\Modules\MasterData\Models\CargoType;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;

/**
 * The look-ups of the P-35 berthing request form (BE-LK1): vessel types, cargo types with the terminals that handle
 * them, and stored vessels. Reads only, `ability:port-state.read`, no terminal scope.
 */
class VesselLookupController extends Controller
{
    /**
     * GET /api/v1/vessel-types: a page ordered by code; 401, 403, 422.
     */
    public function vesselTypes(ReferenceListRequest $request): VesselTypeCollection
    {
        return new VesselTypeCollection($request->page()->paginate(VesselType::query()->orderBy('code')));
    }

    /**
     * GET /api/v1/cargo-types: a page ordered by code, each with `terminal_ids`; 401, 403, 422.
     */
    public function cargoTypes(ReferenceListRequest $request): CargoTypeCollection
    {
        return new CargoTypeCollection($request->page()->paginate(CargoType::query()->with('terminalCargoTypes')->orderBy('code')));
    }

    /**
     * GET /api/v1/vessels: a page ordered by name then id; filters `imo_number` (exact) and `q` (start of the IMO
     * number, or part of the name or call sign); 401, 403, 422.
     */
    public function vessels(VesselIndexRequest $request): VesselCollection
    {
        $filters = $request->validated();
        $query = Vessel::query()
            ->with('vesselType')
            ->when(isset($filters['imo_number']), fn ($query) => $query->where('imo_number', $filters['imo_number']))
            ->when(isset($filters['q']), function ($query) use ($filters) {
                $escaped = addcslashes($filters['q'], '\%_');

                return $query->where(fn ($match) => $match
                    ->where('imo_number', 'like', $escaped.'%')
                    ->orWhere('name', 'like', '%'.$escaped.'%')
                    ->orWhere('call_sign', 'like', '%'.$escaped.'%'));
            })
            ->orderBy('name')
            ->orderBy('id');

        return new VesselCollection($request->page()->paginate($query));
    }
}
