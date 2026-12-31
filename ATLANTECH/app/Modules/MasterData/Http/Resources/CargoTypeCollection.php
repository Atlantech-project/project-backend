<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of cargo types in the CT-01 list shape.
 */
class CargoTypeCollection extends PaginatedCollection
{
    public $collects = CargoTypeResource::class;
}
