<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of safety constraints in the CT-01 list shape.
 */
class SafetyConstraintCollection extends PaginatedCollection
{
    public $collects = SafetyConstraintResource::class;
}
