<?php

namespace App\Modules\Baplie\Http\Resources;

use App\Modules\Shared\Http\Resources\PaginatedCollection;

/**
 * A page of parse issues in the CT-01 list shape (P3-H4).
 */
class BaplieParseIssueCollection extends PaginatedCollection
{
    public $collects = BaplieParseIssueResource::class;
}
