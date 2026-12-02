<?php

namespace App\Modules\Berthing\Events;

use App\Modules\Berthing\Enums\BerthingRequestStatus;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A berthing request moved from one status to another (P3-G2). P3-I4 turns it into the SSE event `REQUEST_STATUS_CHANGED`
 * (CT-05, `contracts/realtime-sse.md:58`). Dispatched inside the write transaction by `BerthingRequestTransitions`;
 * listeners run only after the outermost commit and never after a rollback.
 */
final class BerthingRequestStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $berthingRequestId,
        public readonly BerthingRequestStatus $from,
        public readonly BerthingRequestStatus $to,
        public readonly ?int $actorId,
    ) {}
}
