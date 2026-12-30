<?php

namespace App\Modules\Dispatch\Services;

use App\Modules\Access\Models\User;
use App\Modules\Access\Services\TerminalSupervisors;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Enums\PlanComponentReservationState;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Support\VersionToken;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Puts one supervisor on one or more yard tasks of a terminal (P5-M4): the first assignment, a change on one ship, and the
 * handover of a whole shift are the same write. All tasks are saved, or none. The roster assigns through the same locks (P5-M5).
 */
class SupervisorAssignment
{
    /**
     * Another writer may lock the same rows in another order; MySQL then rolls one of them back, and it tries again.
     */
    private const int DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private readonly AuditService $audit,
        private readonly TaskAssignment $assignment,
        private readonly TerminalSupervisors $supervisors,
        private readonly YardTasks $tasks,
    ) {}

    /**
     * @param  list<array{id: int, version: string}>  $tasks  Each task once, with the version the user is looking at.
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     * @return list<int> The ids, in the order they were sent.
     *
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT for a task that is `DONE` or whose plan has ended.
     * @throws ValidationException 422 for a task that is not a yard task of this terminal, or a person who may not be chosen.
     */
    public function assign(int $terminalId, int $supervisorId, array $tasks, User $actor, string $route): array
    {
        $refusedId = null;

        try {
            DB::transaction(function () use ($terminalId, $supervisorId, $tasks, $actor, &$refusedId): void {
                $ids = array_column($tasks, 'id');
                $locked = $this->lock($terminalId, $supervisorId, $ids);
                $this->assertYardTasks($ids, $locked);

                // The versions before the business rules (FR-GL-01).
                foreach ($tasks as $task) {
                    $refusedId = $task['id'];
                    VersionToken::assertCurrent($locked->find($task['id']), $task['version']);
                }

                $supervisor = $this->supervisors->of($terminalId)->find($supervisorId)
                    ?? throw ValidationException::withMessages(['supervisor_user_id' => ['errors.terminal_tasks.supervisor_unavailable']]);
                $open = $this->tasks->open($terminalId)->whereKey($ids)->pluck('id')->all();

                foreach ($ids as $id) {
                    $refusedId = $id;
                    $task = $locked->find($id);

                    if (! in_array($id, $open, true)) {
                        throw ApiProblemException::conflict('errors.terminal_tasks.'.($this->hasEnded($task) ? 'not_open' : 'done'));
                    }

                    // Also for the supervisor the task already has: the officer's choice is what keeps them after their shift (P5-M5).
                    $this->assignment->assign($task, $supervisor, $actor);
                }
            }, self::DEADLOCK_ATTEMPTS);
        } catch (ApiProblemException $refusal) {
            $reason = $refusal->errorCode === ErrorCode::VersionConflict ? 'stale_version' : Str::afterLast((string) $refusal->messageKey, '.');
            $this->audit->rejectedAttempt($route, $refusal->errorCode, $reason, $actor->id, $actor->username, (new PlanComponent)->getTable(), $refusedId);

            throw $refusal;
        }

        return array_column($tasks, 'id');
    }

    /**
     * One task the roster decides (P5-M5). Nothing is refused or audited when it no longer applies: the next run looks again.
     *
     * @param  Closure(PlanComponent): bool  $stillApplies  Asked under the locks, with the task as `YardTasks::withDetails()` reads it.
     */
    public function assignFromRoster(int $taskId, int $terminalId, int $supervisorId, Closure $stillApplies): bool
    {
        return DB::transaction(function () use ($taskId, $terminalId, $supervisorId, $stillApplies): bool {
            $locked = $this->lock($terminalId, $supervisorId, [$taskId])->first();
            $task = $this->tasks->withDetails($this->tasks->open($terminalId))->find($taskId);
            $supervisor = $this->supervisors->of($terminalId)->find($supervisorId);

            if ($locked === null || $task === null || $supervisor === null || ! $stillApplies($task)) {
                return false;
            }

            $this->assignment->assign($locked, $supervisor, null);

            return true;
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Every lock comes before the first plain read, which would fix the snapshot (REPEATABLE READ) and hide a report or a role
     * change that was committed while this one waited. The order: the supervisor, whose deactivation or role change takes the
     * same row (P2-E1, P2-E2); the tasks by id; their plans by id. A tablet's report also takes the task before its plan.
     *
     * @param  list<int>  $ids
     * @return Collection<int, PlanComponent>
     */
    private function lock(int $terminalId, int $supervisorId, array $ids): Collection
    {
        User::query()->whereKey($supervisorId)->sharedLock()->first();
        $locked = $this->tasks->of($terminalId)->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        $plans = OperationalPlan::query()->whereKey($locked->pluck('operational_plan_id')->unique())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return $locked->each(fn (PlanComponent $task) => $task->setRelation('operationalPlan', $plans->get($task->operational_plan_id)));
    }

    /**
     * The same answer for an unknown id, a pilot or tug task and a task of another terminal, so it tells nothing about them.
     *
     * @param  list<int>  $ids
     * @param  Collection<int, PlanComponent>  $locked
     */
    private function assertYardTasks(array $ids, Collection $locked): void
    {
        $errors = [];

        foreach ($ids as $index => $id) {
            if (! $locked->contains('id', $id)) {
                $errors["tasks.{$index}.id"] = ['validation.exists'];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function hasEnded(PlanComponent $task): bool
    {
        return $task->operationalPlan->status !== OperationalPlanStatus::Confirmed
            || $task->reservation_state !== PlanComponentReservationState::Reserved;
    }
}
