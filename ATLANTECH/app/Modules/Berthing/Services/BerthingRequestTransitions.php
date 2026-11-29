<?php

namespace App\Modules\Berthing\Services;

use App\Modules\Access\Models\User;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestStatusHistory;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The life cycle of a berthing request (SM-4) and the only writer of its status history (FR-BR-10). P3-G1 writes the first
 * row; the transitions between statuses arrive with P3-G2.
 */
class BerthingRequestTransitions
{
    /**
     * The first history row of a new request: from nothing to `SUBMITTED`.
     *
     * @throws LogicException Without an open transaction, or for a request that is not `SUBMITTED`.
     */
    public function recordCreation(BerthingRequest $request, User $actor): BerthingRequestStatusHistory
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The history row is written in the same transaction as the request.');
        }

        if ($request->status !== BerthingRequestStatus::Submitted) {
            throw new LogicException('A new berthing request starts as SUBMITTED.');
        }

        return $request->berthingRequestStatusHistories()->create([
            'from_status' => null,
            'to_status' => BerthingRequestStatus::Submitted,
            'changed_by' => $actor->id,
            'changed_at' => now(),
        ]);
    }
}
