<?php

namespace App\Modules\Dispatch\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A component of a confirmed plan got a person, or another one (P5-M4). Becomes the SSE event `ASSIGNMENT_CHANGED`, and later
 * the `PLAN_ASSIGNMENT` notification (P5-N1). Listeners run only after the commit and never after a rollback.
 */
final class TaskAssigned implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $planComponentId,
        public readonly int $userId,
        public readonly ?int $previousUserId,
        public readonly ?int $actorId,
    ) {}
}
