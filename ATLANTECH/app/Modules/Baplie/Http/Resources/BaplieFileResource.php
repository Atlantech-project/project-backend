<?php

namespace App\Modules\Baplie\Http\Resources;

use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A BAPLIE file (P3-H1, P-31). `storage_path` (internal) and `staged_payload` (commercially sensitive) are never sent.
 * `uploader`, `vessel`, `latest_parse_run` and `issue_counts` (P3-H4) are present when loaded: the list and the single file
 * load them, the upload and the withdraw do not.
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
            'uploader' => $this->whenLoaded('uploadedBy', fn (): array => ['id' => $this->uploadedBy->id, 'name' => $this->uploadedBy->name]),
            'vessel' => $this->whenLoaded('vessel', fn (): array => [
                'id' => $this->vessel->id,
                'imo_number' => $this->vessel->imo_number,
                'name' => $this->vessel->name,
            ]),
            'latest_parse_run' => $this->whenLoaded('latestParseRun', fn (): ?array => $this->latestParseRun === null ? null : [
                'status' => $this->latestParseRun->status,
                'outcome' => $this->latestParseRun->outcome,
                'error_category' => $this->latestParseRun->error_category,
                'container_count' => $this->latestParseRun->container_count,
                'queued_at' => $this->latestParseRun->queued_at,
                'finished_at' => $this->latestParseRun->finished_at,
            ]),
            'issue_counts' => $this->when(array_key_exists('error_issues_count', $this->resource->getAttributes()), fn (): array => [
                'error' => (int) $this->error_issues_count,
                'warning' => (int) $this->warning_issues_count,
            ]),
        ];
    }
}
