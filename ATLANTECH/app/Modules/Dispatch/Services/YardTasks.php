<?php

namespace App\Modules\Dispatch\Services;

use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Enums\PlanComponentReservationState;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Enums\ComponentType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The yard tasks of a terminal (`TERMINAL_OPS` components, P5-M4). `actual_status_updates` belongs to Execution, a later module,
 * so it is read through the query builder (ModuleArchitectureTest).
 */
class YardTasks
{
    private const array RELATIONS = [
        'operationalPlan.berthingRequest.vessel',
        'operationalPlan.planComponents.berth',
        'assignedUser.activeRoleAssignment.organizationUnit',
        'assignedBy',
    ];

    /**
     * @param  int|null  $terminalId  Null for every terminal.
     * @return Builder<PlanComponent>
     */
    public function of(?int $terminalId = null): Builder
    {
        return PlanComponent::query()
            ->where('plan_components.component_type', ComponentType::TerminalOps)
            ->when($terminalId !== null, fn (Builder $tasks) => $tasks->where('plan_components.terminal_id', $terminalId));
    }

    /**
     * Work still to do: the plan stands, the component is booked, and nobody reported it `DONE`.
     *
     * @param  int|null  $terminalId  Null for every terminal.
     * @return Builder<PlanComponent>
     */
    public function open(?int $terminalId = null): Builder
    {
        return $this->of($terminalId)
            ->where('plan_components.reservation_state', PlanComponentReservationState::Reserved)
            ->whereHas('operationalPlan', fn (Builder $plan) => $plan->where('status', OperationalPlanStatus::Confirmed))
            ->whereNotExists($this->doneReport(...));
    }

    /**
     * @return Builder<PlanComponent>
     */
    public function done(int $terminalId): Builder
    {
        return $this->of($terminalId)->whereExists($this->doneReport(...));
    }

    /**
     * What the list and the roster need of each task, without a query per row. `reported_status` and `started_at` (the server time
     * of the first report) are null until the first report.
     *
     * @param  Builder<PlanComponent>  $tasks
     * @return Builder<PlanComponent>
     */
    public function withDetails(Builder $tasks): Builder
    {
        return $tasks->with(self::RELATIONS)
            ->select('plan_components.*')
            ->selectSub(DB::table('actual_status_updates')->select('status')
                ->whereColumn('plan_component_id', 'plan_components.id')
                ->orderByDesc('id')->limit(1), 'reported_status')
            ->selectSub(DB::table('actual_status_updates')->selectRaw('min(received_at)')
                ->whereColumn('plan_component_id', 'plan_components.id'), 'started_at');
    }

    /**
     * Any report of the task, for a `whereExists`.
     */
    public function report(QueryBuilder $reports): void
    {
        $reports->from('actual_status_updates')->whereColumn('actual_status_updates.plan_component_id', 'plan_components.id');
    }

    private function doneReport(QueryBuilder $reports): void
    {
        $this->report($reports);
        $reports->where('actual_status_updates.status', 'DONE');
    }
}
