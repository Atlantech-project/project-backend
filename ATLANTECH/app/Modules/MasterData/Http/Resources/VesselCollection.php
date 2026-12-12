<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of vessels in the CT-01 list shape.
 */
class VesselCollection extends PaginatedCollection
{
    public $collects = VesselResource::class;
}
