<?php

namespace App\Modules\Dispatch\Services;

use App\Modules\Access\Models\User;
use App\Modules\Access\Services\TerminalSupervisors;
use App\Modules\MasterData\Models\TerminalSupervisorSchedule;
use App\Modules\MasterData\Services\PortClock;
use App\Modules\MasterData\Services\ShiftInterval;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes a yard supervisor off a shift (P5-M5). Adding follows the rules of the other schedules (`ShiftScheduleService`); removing
 * has one more: a shift with yard work keeps at least one supervisor.
 */
class SupervisorRoster
{
    private const int DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private readonly AuditService $audit,
        private readonly TerminalSupervisors $supervisors,
        private readonly YardTasks $tasks,
    ) {}

    /**
     * Every entry of the shift is locked, so two removals at once cannot both see the other one's supervisor.
     *
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ApiProblemException 409 `errors.schedules.last_supervisor`.
     * @throws ValidationException 422 `errors.schedules.past_date` on `shift_date`: past entries are history.
     * @throws ModelNotFoundException 404 when another request removed the entry first.
     */
    public function remove(TerminalSupervisorSchedule $entry, User $actor, string $route): void
    {
        $isLast = DB::transaction(function () use ($entry, $actor): bool {
            $ofShift = TerminalSupervisorSchedule::query()
                ->where('terminal_id', $entry->terminal_id)
                ->where('shift_date', $entry->shift_date->toDateString())
                ->where('port_shift_id', $entry->port_shift_id)
                ->orderBy('id')->lockForUpdate()->get();
            $locked = $ofShift->find($entry->id) ?? throw (new ModelNotFoundException)->setModel(TerminalSupervisorSchedule::class, [$entry->id]);

            if ($locked->shift_date->toDateString() < PortClock::today()) {
                throw ValidationException::withMessages(['shift_date' => ['errors.schedules.past_date']]);
            }

            // A supervisor who was deactivated or moved away covers nothing, so they neither count nor are kept.
            $covering = $this->supervisors->of($locked->terminal_id)->whereKey($ofShift->pluck('supervisor_user_id'))->pluck('id')->all();

            if ($covering === [$locked->supervisor_user_id] && $this->hasYardWork($locked)) {
                return true;
            }

            $locked->delete();
            $this->audit->recordDeleted($locked, $actor->id);

            return false;
        }, self::DEADLOCK_ATTEMPTS);

        if ($isLast) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, 'last_supervisor', $actor->id, $actor->username, $entry->getTable(), $entry->id);

            throw ApiProblemException::conflict('errors.schedules.last_supervisor');
        }
    }

    /**
     * An open yard task that runs during the shift: by its plan, because the work started early, or because the ship is still there
     * after its planned end. A shift that is already over has none.
     */
    private function hasYardWork(TerminalSupervisorSchedule $entry): bool
    {
        $shift = ShiftInterval::of($entry->shift_date->toDateString(), $entry->portShift, PortClock::timezone());

        if ($shift->end->lessThanOrEqualTo(now())) {
            return false;
        }

        return $this->tasks->open($entry->terminal_id)
            ->where(fn (Builder $task) => $task
                ->where('plan_components.planned_start', '<', $shift->end)
                ->orWhereExists($this->tasks->report(...)))
            ->where(fn (Builder $task) => $task
                ->where('plan_components.planned_end', '>', $shift->start)
                ->when($shift->start->lessThanOrEqualTo(now()), fn (Builder $overdue) => $overdue->orWhere('plan_components.planned_end', '<=', now())))
            ->exists();
    }
}
