<?php

namespace App\Modules\Baplie\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of manifest lines in the CT-01 list shape (P3-H4).
 */
class ManifestContainerCollection extends PaginatedCollection
{
    public $collects = ManifestContainerResource::class;
}
