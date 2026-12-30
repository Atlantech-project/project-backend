<?php

namespace App\Modules\Dispatch\Services;

use App\Modules\Access\Services\TerminalSupervisors;
use App\Modules\Dispatch\Enums\YardTaskAttention;
use App\Modules\MasterData\Services\SupervisorsOnShift;
use App\Modules\Plan\Models\PlanComponent;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Who the roster puts on an open yard task, and when the officer has to act (P5-M5). It never picks between two people. The
 * assignment and the list use the same rules, so the page never contradicts what the system does. The task comes from
 * `YardTasks::withDetails()`.
 */
class RosterRule
{
    public function __construct(
        private readonly TerminalSupervisors $supervisors,
        private readonly SupervisorsOnShift $roster,
    ) {}

    /**
     * The supervisor to assign now, or null to leave the task as it is.
     */
    public function supervisorFor(PlanComponent $task, CarbonInterface $now): ?int
    {
        // Work that runs belongs to the shift of now, however long the ship stays; work ahead to the shift it starts in.
        $onShift = $this->roster->userIds((int) $task->terminal_id, $this->roster->shiftAt($this->isUnderWay($task, $now) ? $now : $task->planned_start));

        if ($this->isAvailable($task) && (in_array($task->assigned_user_id, $onShift, true) || $this->stands($task, $now))) {
            return null;
        }

        return count($onShift) === 1 ? $onShift[0] : null;
    }

    public function attention(PlanComponent $task, CarbonInterface $now): ?YardTaskAttention
    {
        return match (true) {
            $task->getAttribute('reported_status') === 'DONE' => null,
            $task->assigned_user_id === null => YardTaskAttention::Unassigned,
            ! $this->isAvailable($task) => YardTaskAttention::SupervisorUnavailable,
            $this->isUnderWay($task, $now)
                && ! $this->stands($task, $now)
                && ! in_array($task->assigned_user_id, $this->roster->userIds((int) $task->terminal_id, $this->roster->shiftAt($now)), true) => YardTaskAttention::ShiftEnded,
            default => null,
        };
    }

    /**
     * Sets `attention` on each task, for `YardTaskResource`.
     *
     * @param  iterable<PlanComponent>  $tasks
     */
    public function mark(iterable $tasks): void
    {
        $now = now();

        foreach ($tasks as $task) {
            $task->setAttribute('attention', $this->attention($task, $now));
        }
    }

    private function isAvailable(PlanComponent $task): bool
    {
        return $task->assignedUser !== null && $this->supervisors->includes($task->assignedUser, (int) $task->terminal_id);
    }

    private function isUnderWay(PlanComponent $task, CarbonInterface $now): bool
    {
        return $task->getAttribute('reported_status') !== null || $task->planned_start->lessThanOrEqualTo($now);
    }

    /**
     * Whether the present supervisor keeps the ship although they are not on shift. The officer's choice stands until the end of the
     * shift it was made for: the one in which the work is planned to start, or the one in which the officer chose when that was
     * later or the work was already running. When the ship comes more than one shift early, it ends with the shift in which the work
     * started. A supervisor of the roster who starts in a shift before the planned one keeps the ship
     * until that shift ends, so it does not go to somebody else for the last minutes. Neither end moves as time passes.
     */
    private function stands(PlanComponent $task, CarbonInterface $now): bool
    {
        if ($task->assigned_at === null) {
            return false;
        }

        $startedAt = $task->getAttribute('started_at');
        $startedAt = $startedAt === null ? null : CarbonImmutable::parse($startedAt, 'UTC');
        $isChosenWhileRunning = $startedAt !== null && $task->assigned_at->greaterThanOrEqualTo($startedAt);

        $decidedFor = match (true) {
            $task->assigned_by !== null => match (true) {
                $isChosenWhileRunning => $task->assigned_at,
                $startedAt !== null && $this->isShiftsAhead($startedAt, $task->planned_start) => $startedAt,
                default => $task->assigned_at->max($task->planned_start),
            },
            $startedAt !== null && ! $isChosenWhileRunning && $this->roster->shiftEndAfter($startedAt)?->lessThanOrEqualTo($task->planned_start) => $startedAt,
            default => null,
        };

        return $decidedFor !== null && ($this->roster->shiftEndAfter($decidedFor)?->greaterThan($now) ?? true);
    }

    /**
     * Whether another shift lies between the one of the start, or the gap it fell in, and the planned one.
     */
    private function isShiftsAhead(CarbonInterface $startedAt, CarbonInterface $plannedStart): bool
    {
        $end = $this->roster->shiftEndAfter($startedAt);

        if ($end === null) {
            return false;
        }

        $nextShiftStart = $this->roster->shiftAt($end) !== null ? $end : $this->roster->shiftEndAfter($end);
        $plannedShiftStart = $this->roster->shiftAt($plannedStart)?->interval->start ?? $plannedStart;

        return $nextShiftStart->lessThan($plannedShiftStart);
    }
}
