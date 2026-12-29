<?php

namespace App\Modules\Execution\Services;

use App\Modules\Access\Models\User;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Enums\PlanComponentReservationState;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Enums\TerminalType;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;

/**
 * Port Staff record that the vessel left (the Backend lead's rule): only then are the plan and the request
 * `COMPLETED`. All field tasks must be `DONE`, and for a container ship at a container terminal the yard part too.
 */
class VesselDeparture
{
    private const string CONTAINER_VESSEL_TYPE = 'CONTAINER';

    public function __construct(
        private readonly AuditService $audit,
        private readonly BerthingRequestTransitions $transitions,
    ) {}

    /**
     * @throws ApiProblemException 409 when the request has no plan to complete, a task or the yard is open, or the
     *                             version is stale.
     */
    public function record(BerthingRequest $request, string $version, User $actor, string $route): BerthingRequest
    {
        $outcome = $this->audit->transaction(function () use ($request, $version, $actor, $route): BerthingRequest|string {
            $locked = VersionToken::lockAndAssert($request, $version);
            $plan = OperationalPlan::query()->where('berthing_request_id', $locked->id)
                ->where('status', OperationalPlanStatus::Confirmed)->lockForUpdate()->first();

            // Returned, not thrown, so that the refusal is audited outside this transaction.
            if ($plan === null || ! $locked->status->canMoveTo(BerthingRequestStatus::Completed)) {
                return 'illegal_transition';
            }

            if ($this->hasOpenTask($plan)) {
                return 'tasks_open';
            }

            if ($this->yardIsOpen($locked, $plan)) {
                return 'yard_open';
            }

            $plan->update(['status' => OperationalPlanStatus::Completed]);
            $this->audit->record(AuditLogAction::StatusChange, $plan->getTable(), $plan->id, $actor->id,
                ['status' => OperationalPlanStatus::Confirmed->value],
                ['status' => OperationalPlanStatus::Completed->value],
            );

            return $this->transitions->transition($locked, BerthingRequestStatus::Completed, $actor, $route);
        });

        if (is_string($outcome)) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, $outcome, $actor->id, $actor->username, $request->getTable(), $request->id);

            throw ApiProblemException::conflict("errors.berthing_requests.{$outcome}");
        }

        return $outcome;
    }

    /**
     * Nobody reports the `BERTH` component, so it is not a task. A component a re-plan `RELEASED` (FR-PL-09) is never
     * done, so it does not count.
     */
    private function hasOpenTask(OperationalPlan $plan): bool
    {
        return PlanComponent::query()->where('operational_plan_id', $plan->id)
            ->where('component_type', '!=', ComponentType::Berth)
            ->where('reservation_state', '!=', PlanComponentReservationState::Released)
            ->whereNotIn('id', ActualStatusUpdate::query()->select('plan_component_id')->where('status', 'DONE'))
            ->exists();
    }

    /**
     * SM-5 and Coding Notes: the yard part of a container ship at a container terminal is done by the export to the TOS
     * or by the terminal's own status (its `TERMINAL_OPS` task, already checked to be `DONE`). Any other vessel or
     * terminal has no yard part: no yard recommendation is ever requested for it.
     */
    private function yardIsOpen(BerthingRequest $request, OperationalPlan $plan): bool
    {
        if ($request->vessel()->first()?->vesselType->code !== self::CONTAINER_VESSEL_TYPE
            || $request->requestedTerminal()->first()?->terminal_type !== TerminalType::Container) {
            return false;
        }

        if (PlanComponent::query()->where('operational_plan_id', $plan->id)
            ->where('component_type', ComponentType::TerminalOps)
            ->where('reservation_state', '!=', PlanComponentReservationState::Released)
            ->exists()) {
            return false;
        }

        $latest = DB::table('terminal_recommendations as t')
            ->join('recommendations as r', 'r.id', '=', 't.recommendation_id')
            ->where('r.berthing_request_id', $request->id)
            ->where('t.rec_type', 'YARD_PLACEMENT')
            ->orderByDesc('t.id')
            ->value('t.lifecycle_status');

        return $latest !== 'EXPORTED_TO_TOS';
    }
}
