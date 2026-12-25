<?php

namespace App\Modules\Execution\Services;

use App\Modules\Execution\Enums\TaskLabel;
use App\Modules\Execution\Models\TaskLabelRecord;

/**
 * Sets and clears the `system_label` of a task for a user (CT-07 section 4, DEC-58).
 */
class TaskLabels
{
    public function updated(int $planComponentId, int $userId): void
    {
        $current = TaskLabelRecord::query()->where('plan_component_id', $planComponentId)->where('user_id', $userId)->first();

        // A task that was taken away stays OVERRIDDEN.
        if ($current?->label !== TaskLabel::Overridden) {
            $this->set($planComponentId, $userId, TaskLabel::Updated);
        }
    }

    public function overridden(int $planComponentId, int $userId): void
    {
        $this->set($planComponentId, $userId, TaskLabel::Overridden);
    }

    /**
     * The task is newly this user's: nothing from before applies.
     */
    public function forget(int $planComponentId, int $userId): void
    {
        TaskLabelRecord::query()->where('plan_component_id', $planComponentId)->where('user_id', $userId)->delete();
    }

    /**
     * The user sent ACKNOWLEDGE or STATUS_UPDATE for the task (P5-O2, P5-O3, P5-O4).
     */
    public function clearUpdated(int $planComponentId, int $userId): void
    {
        TaskLabelRecord::query()->where('plan_component_id', $planComponentId)->where('user_id', $userId)
            ->where('label', TaskLabel::Updated)->first()?->fill(['label' => null])->save();
    }

    private function set(int $planComponentId, int $userId, TaskLabel $label): void
    {
        $record = TaskLabelRecord::query()->firstOrNew(['plan_component_id' => $planComponentId, 'user_id' => $userId]);
        $record->fill(['label' => $label, 'set_at' => now()]);
        $record->updated_at = now();
        $record->save();
    }
}
