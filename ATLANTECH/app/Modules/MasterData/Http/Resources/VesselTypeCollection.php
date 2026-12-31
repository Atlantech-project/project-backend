<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of vessel types in the CT-01 list shape.
 */
class VesselTypeCollection extends PaginatedCollection
{
    public $collects = VesselTypeResource::class;
}
