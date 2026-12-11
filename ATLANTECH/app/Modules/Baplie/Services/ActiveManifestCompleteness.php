<?php

namespace App\Modules\Baplie\Services;

use App\Modules\Baplie\Models\ContainerManifestEntry;
use App\Modules\Shared\Support\ManifestCompletenessCheck;
use Illuminate\Validation\ValidationException;

/**
 * The manifest gate before customs approval (P3-H8, AIBD-035, CT-12). Only the request's ACTIVE file counts: Part 1 and
 * the yard read no other (CT-12 run flow). A request without an ACTIVE file has no incomplete line. The lines and the
 * rule are the scopes the `MISSING` filter of P-33 uses (P3-H4), so the screen and the gate always agree.
 */
class ActiveManifestCompleteness implements ManifestCompletenessCheck
{
    public function assertComplete(int $berthingRequestId): void
    {
        $hasIncompleteLine = ContainerManifestEntry::query()
            ->ofActiveFileOf($berthingRequestId)
            ->incomplete()
            ->exists();

        if ($hasIncompleteLine) {
            throw ValidationException::withMessages(['manifest' => 'errors.berthing_requests.manifest_incomplete']);
        }
    }
}
