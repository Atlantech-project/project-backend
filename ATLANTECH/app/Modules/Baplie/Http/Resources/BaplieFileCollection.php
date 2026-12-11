<?php

namespace App\Modules\Baplie\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of BAPLIE files in the CT-01 list shape (P3-H4).
 */
class BaplieFileCollection extends PaginatedCollection
{
    public $collects = BaplieFileResource::class;
}
