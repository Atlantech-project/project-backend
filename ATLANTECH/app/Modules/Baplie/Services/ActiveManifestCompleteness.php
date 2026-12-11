<?php

namespace App\Modules\Baplie\Services;

use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\ContainerManifestEntry;
use App\Modules\Shared\Support\ManifestCompletenessCheck;
use Illuminate\Validation\ValidationException;

/**
 * The manifest gate before customs approval (P3-H8, AIBD-035, CT-12). Only the request's ACTIVE file counts: Part 1 and
 * the yard read no other (CT-12 run flow). A request without an ACTIVE file has no incomplete line.
 */
class ActiveManifestCompleteness implements ManifestCompletenessCheck
{
    public function assertComplete(int $berthingRequestId): void
    {
        $hasIncompleteLine = ContainerManifestEntry::query()
            ->whereIn('baplie_file_id', BaplieFile::query()
                ->select('id')
                ->where('berthing_request_id', $berthingRequestId)
                ->where('status', BaplieFileStatus::Active))
            ->where(fn ($line) => $line->whereNull('full_empty')->orWhereNull('port_of_discharge'))
            ->exists();

        if ($hasIncompleteLine) {
            throw ValidationException::withMessages(['manifest' => 'errors.berthing_requests.manifest_incomplete']);
        }
    }
}
