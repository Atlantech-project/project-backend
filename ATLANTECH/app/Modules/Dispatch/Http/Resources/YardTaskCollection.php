<?php

namespace App\Modules\Dispatch\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

class YardTaskCollection extends PaginatedCollection
{
    public $collects = YardTaskResource::class;
}
