<?php

namespace App\Modules\Berthing\Http\Requests;

use App\Modules\Access\Enums\AccessRefusalReason;
use App\Modules\Access\Services\AccessRefusal;
use App\Modules\Berthing\Models\BerthingRequest;

/**
 * Body of `POST /api/v1/berthing-requests/{berthingRequest}/resubmit` (P3-G3). Only the user who created the request
 * resubmits it (FR-BR-08, P3-G2 Q6): anyone else gets 403, audited, before the body is validated.
 */
class ResubmitBerthingRequestRequest extends BerthingRequestDecisionRequest
{
    public function authorize(): bool
    {
        $berthingRequest = $this->route('berthingRequest');

        if ($berthingRequest instanceof BerthingRequest && (int) $berthingRequest->submitted_by !== $this->user()->id) {
            app(AccessRefusal::class)->refuse($this, $this->user(), AccessRefusalReason::NotOwnTask);
        }

        return true;
    }
}
