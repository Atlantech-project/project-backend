<?php

namespace App\Modules\Baplie\Http\Resources;

use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A BAPLIE file (P3-H1, P-31). `storage_path` (internal) and `staged_payload` (commercially sensitive) are never sent.
 *
 * @mixin BaplieFile
 */
class BaplieFileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'berthing_request_id' => (int) $this->berthing_request_id,
            'vessel_id' => (int) $this->vessel_id,
            'file_hash_sha256' => $this->file_hash_sha256,
            'status' => $this->status,
            'parse_status' => $this->parse_status,
            'is_manually_corrected' => $this->is_manually_corrected,
            'uploaded_by' => (int) $this->uploaded_by,
            'uploaded_at' => $this->uploaded_at,
            'version' => VersionToken::of($this->resource),
        ];
    }
}
