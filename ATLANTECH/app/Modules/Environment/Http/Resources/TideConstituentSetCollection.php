<?php

namespace App\Modules\Environment\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of tide constituent sets in the CT-01 list shape.
 */
class TideConstituentSetCollection extends PaginatedCollection
{
    public $collects = TideConstituentSetResource::class;
}
