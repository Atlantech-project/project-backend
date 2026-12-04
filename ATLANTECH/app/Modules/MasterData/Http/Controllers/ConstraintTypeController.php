<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\MasterData\Http\Requests\ReferenceListRequest;
use App\Modules\MasterData\Http\Resources\ConstraintTypeCollection;
use App\Modules\MasterData\Models\ConstraintType;

/**
 * The constraint types (seeded by CT-18, read-only) for the P-59 form (P2-F5).
 */
class ConstraintTypeController extends Controller
{
    /**
     * GET /api/v1/constraint-types: a page ordered by code; 401, 403, 422.
     */
    public function index(ReferenceListRequest $request): ConstraintTypeCollection
    {
        return new ConstraintTypeCollection($request->page()->paginate(ConstraintType::query()->orderBy('code')));
    }
}
