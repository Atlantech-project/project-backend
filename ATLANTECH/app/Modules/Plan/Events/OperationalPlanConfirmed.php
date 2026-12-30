<?php

namespace App\Modules\Plan\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A plan was confirmed and its resources are booked (P4-L1). It becomes the SSE event `PLAN_CONFIRMED` here, and the yard
 * request of a container ship later (P6-P1). Listeners run only after the outermost commit and never after a rollback.
 */
final class OperationalPlanConfirmed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $operationalPlanId,
        public readonly int $berthingRequestId,
        public readonly int $actorId,
    ) {}
}
