<?php

namespace App\Modules\Dispatch\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

class TerminalSupervisorCollection extends PaginatedCollection
{
    public $collects = TerminalSupervisorResource::class;
}
