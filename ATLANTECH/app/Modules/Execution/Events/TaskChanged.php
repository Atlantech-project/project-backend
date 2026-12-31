<?php

namespace App\Modules\Execution\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A field task was assigned to this user, changed, or taken from them (P5-N2). Becomes `TASK_UPDATED` on the user's tablets
 * (CT-06 §2). Dispatched inside the writer's transaction; listeners run only after the commit and never after a rollback.
 */
final class TaskChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $planComponentId,
        public readonly int $userId,
    ) {}
}
