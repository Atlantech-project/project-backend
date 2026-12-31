<?php

namespace App\Modules\Dispatch\Services;

use App\Modules\Access\Models\User;
use App\Modules\Dispatch\Events\TaskAssigned;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Audit\AuditService;

/**
 * Saves who works on a component, with its audit row (P5-M4, FR-DP-03). The caller has locked the component and checked
 * everything: who may be chosen and which states allow it differ per component type. The status of the task is derived, so it is
 * not touched: a `STARTED` task stays `STARTED` with its new person.
 */
class TaskAssignment
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * Inside the caller's transaction.
     *
     * @param  User|null  $actor  Null when the system assigns.
     */
    public function assign(PlanComponent $locked, User $person, ?User $actor): void
    {
        $previous = $locked->assigned_user_id;

        $locked->update(['assigned_user_id' => $person->id, 'assigned_by' => $actor?->id, 'assigned_at' => now()]);
        $this->audit->recordUpdated($locked, $actor?->id);

        TaskAssigned::dispatch($locked->id, $person->id, $previous, $actor?->id);
    }
}
