<?php

namespace App\Modules\Execution\Observers;

use App\Modules\Execution\Events\TaskChanged;
use App\Modules\Execution\Services\TaskLabels;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Enums\ComponentType;

/**
 * Labels the tasks an assignment or re-plan changes (CT-07 `system_label`) and tells their users' tablets (`TaskChanged`),
 * so the code that writes `plan_components` needs no extra call. It runs inside the writer's transaction. Only saves through
 * Eloquent are seen.
 */
class PlanComponentObserver
{
    public function __construct(private readonly TaskLabels $labels) {}

    public function updated(PlanComponent $component): void
    {
        $reassigned = $component->wasChanged('assigned_user_id');
        $previous = $reassigned ? $component->getOriginal('assigned_user_id') : null;
        $moved = $component->wasChanged(['planned_start', 'planned_end']);
        // A task shows its berth, tugs and pilot (CT-07 section 4), never the yard supervisor, so a handover changes nothing for
        // the others. A label they cannot clear any more would stay for good on a task that is `DONE`.
        $resources = $component->wasChanged(['berth_id', 'tugboat_id'])
            || ($previous !== null && $component->component_type !== ComponentType::TerminalOps);

        if (! $reassigned && ! $moved && ! $resources) {
            return;
        }

        if ($component->operationalPlan?->status !== OperationalPlanStatus::Confirmed) {
            return;
        }

        if ($previous !== null) {
            $this->labels->overridden($component->id, (int) $previous);
            TaskChanged::dispatch($component->id, (int) $previous);
        }

        if ($component->assigned_user_id !== null) {
            if ($reassigned) {
                $this->labels->forget($component->id, (int) $component->assigned_user_id);
            } elseif ($moved || $resources) {
                $this->labels->updated($component->id, (int) $component->assigned_user_id);
            }

            TaskChanged::dispatch($component->id, (int) $component->assigned_user_id);
        }

        // The other parts of the plan see the changed berth, tug or pilot on their own task.
        if ($resources) {
            PlanComponent::query()->where('operational_plan_id', $component->operational_plan_id)
                ->whereKeyNot($component->id)->whereNotNull('assigned_user_id')->get()
                ->each(function (PlanComponent $other): void {
                    $this->labels->updated($other->id, (int) $other->assigned_user_id);
                    TaskChanged::dispatch($other->id, (int) $other->assigned_user_id);
                });
        }
    }
}
