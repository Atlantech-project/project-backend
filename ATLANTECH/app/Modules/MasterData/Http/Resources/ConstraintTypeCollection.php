<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of constraint types in the CT-01 list shape.
 */
class ConstraintTypeCollection extends PaginatedCollection
{
    public $collects = ConstraintTypeResource::class;
}
