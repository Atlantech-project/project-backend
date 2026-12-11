<?php

namespace App\Modules\Baplie\Http\Resources;

use App\Modules\Baplie\Models\BaplieParseIssue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One diagnostic of a parsed file (P3-H4, P-31). `message` is the parser's English text, shown as it is.
 *
 * @mixin BaplieParseIssue
 */
class BaplieParseIssueResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'severity' => $this->severity,
            'segment_ref' => $this->segment_ref,
            'message' => $this->message,
        ];
    }
}
