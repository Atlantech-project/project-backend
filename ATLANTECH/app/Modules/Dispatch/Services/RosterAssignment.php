<?php

namespace App\Modules\Dispatch\Services;

use App\Modules\Plan\Models\PlanComponent;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Throwable;

/**
 * Puts the supervisor on shift on every open yard task that the roster decides (P5-M5): new ships, and running ones at a shift
 * change. It keeps no memory: each run compares the open tasks with the roster, so a late or repeated run needs nothing special.
 */
class RosterAssignment
{
    public function __construct(
        private readonly YardTasks $tasks,
        private readonly RosterRule $rule,
        private readonly SupervisorAssignment $assignment,
        private readonly ExceptionHandler $exceptions,
    ) {}

    /**
     * @return array{assigned: int, failed: int}
     */
    public function run(): array
    {
        $now = now();
        $result = ['assigned' => 0, 'failed' => 0];

        foreach ($this->tasks->withDetails($this->tasks->open())->lazyById(100, 'plan_components.id', 'id') as $task) {
            try {
                $supervisorId = $this->rule->supervisorFor($task, $now);

                // Asked again under the lock: the officer may have chosen meanwhile, or a tablet reported.
                if ($supervisorId !== null && $this->assignment->assignFromRoster($task->id, (int) $task->terminal_id, $supervisorId,
                    fn (PlanComponent $locked): bool => $this->rule->supervisorFor($locked, $now) === $supervisorId)) {
                    $result['assigned']++;
                }
            } catch (Throwable $failure) {
                // One ship must not stop the others; the next run tries it again.
                $this->exceptions->report($failure);
                $result['failed']++;
            }
        }

        return $result;
    }
}
