<?php

namespace App\Modules\Environment\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Environment\Http\Resources\TideConstituentSetCollection;
use App\Modules\Environment\Http\Resources\TideConstituentSetResource;
use App\Modules\Environment\Models\TideConstituentSet;
use App\Modules\Environment\Services\TideConstituentSetService;
use App\Modules\MasterData\Http\Requests\PageIndexRequest;
use Illuminate\Http\Request;

/**
 * Tide constituent sets (P2-F5, P-59, DEC-38). Reads carry `ability:port-state.read`; activation
 * `ability:safety-constraints.manage` (the Marine Safety Officer). Sets are loaded by the seeder, never edited here.
 */
class TideConstituentSetController extends Controller
{
    public function __construct(private readonly TideConstituentSetService $sets) {}

    /**
     * GET /api/v1/tide-constituent-sets: a page, newest first; 401, 403, 422.
     */
    public function index(PageIndexRequest $request): TideConstituentSetCollection
    {
        $query = TideConstituentSet::query()->withCount('tideConstituentsByConstituentSet')->orderByDesc('valid_from')->orderByDesc('id');

        return new TideConstituentSetCollection($request->page()->paginate($query));
    }

    /**
     * POST /api/v1/tide-constituent-sets/{tideConstituentSet}/activate: 200 (also when already active); 401, 403, 404,
     * 409 (race), 422 (datum mismatch, empty set), 423.
     */
    public function activate(Request $request, TideConstituentSet $tideConstituentSet): TideConstituentSetResource
    {
        $active = $this->sets->activate($tideConstituentSet, $request->user()->id);

        return new TideConstituentSetResource($active->loadCount('tideConstituentsByConstituentSet'));
    }
}
