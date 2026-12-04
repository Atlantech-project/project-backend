<?php

namespace App\Modules\Berthing\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of berthing requests in the CT-01 list shape (P3-G4).
 */
class BerthingRequestCollection extends PaginatedCollection
{
    public $collects = BerthingRequestResource::class;
}
