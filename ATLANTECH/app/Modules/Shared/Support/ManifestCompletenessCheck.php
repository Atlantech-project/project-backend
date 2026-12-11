<?php

namespace App\Modules\Shared\Support;

use Illuminate\Validation\ValidationException;

/**
 * The manifest gate before customs approval (P3-H8, AIBD-035, CT-12). Berthing calls this interface; the Baplie module
 * implements it, so Berthing never imports Baplie.
 */
interface ManifestCompletenessCheck
{
    /**
     * Refuse when a line of the request's ACTIVE BAPLIE file has no `full_empty` or no `port_of_discharge`. A request
     * with no ACTIVE file passes. Call it inside the approval transaction, before the status moves.
     *
     * @throws ValidationException 422 `errors.berthing_requests.manifest_incomplete` on the field `manifest`.
     */
    public function assertComplete(int $berthingRequestId): void;
}
