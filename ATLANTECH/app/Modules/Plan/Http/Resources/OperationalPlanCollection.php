<?php

namespace App\Modules\Plan\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of operational plans in the CT-01 list shape.
 */
class OperationalPlanCollection extends PaginatedCollection
{
    public $collects = OperationalPlanSummaryResource::class;
}
