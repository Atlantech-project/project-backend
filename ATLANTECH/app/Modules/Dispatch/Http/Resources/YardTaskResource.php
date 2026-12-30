<?php

namespace App\Modules\Dispatch\Http\Resources;

use App\Modules\Dispatch\Enums\YardTaskAttention;
use App\Modules\Dispatch\Services\TerminalSupervisors;
use App\Modules\Dispatch\Services\YardTasks;
use App\Modules\Plan\Enums\PlanComponentDerivedStatus;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One yard task for the terminal's office (P5-M4), read with `YardTasks::withDetails()`.
 *
 * @see YardTasks::withDetails()
 *
 * @property PlanComponent $resource
 */
class YardTaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $task = $this->resource;
        $plan = $task->operationalPlan;
        $vessel = $plan->berthingRequest->vessel;
        $berth = $plan->planComponents->firstWhere('component_type', ComponentType::Berth)?->berth;
        $supervisor = $task->assignedUser;
        $isAvailable = $supervisor !== null && app(TerminalSupervisors::class)->includes($supervisor, (int) $task->terminal_id);
        $status = $this->status();

        return [
            'id' => $task->id,
            'version' => VersionToken::of($task),
            'status' => $status->value,
            'vessel' => ['id' => $vessel->id, 'name' => $vessel->name],
            'berth' => $berth === null ? null : ['id' => $berth->id, 'code' => $berth->code],
            'planned_start' => VersionToken::format($task->planned_start),
            'planned_end' => VersionToken::format($task->planned_end),
            'berthing_request_id' => $plan->berthing_request_id,
            'operational_plan_id' => $plan->id,
            'supervisor' => $supervisor === null ? null : ['id' => $supervisor->id, 'name' => $supervisor->name, 'is_available' => $isAvailable],
            'assigned_by' => $task->assignedBy === null ? null : ['id' => $task->assignedBy->id, 'name' => $task->assignedBy->name],
            'assigned_at' => $task->assigned_at === null ? null : VersionToken::format($task->assigned_at),
            'attention' => match (true) {
                $status === PlanComponentDerivedStatus::Done => null,
                $supervisor === null => YardTaskAttention::Unassigned->value,
                ! $isAvailable => YardTaskAttention::SupervisorUnavailable->value,
                default => null,
            },
        ];
    }

    private function status(): PlanComponentDerivedStatus
    {
        $reported = $this->resource->getAttribute('reported_status');

        return match (true) {
            $reported !== null => PlanComponentDerivedStatus::from($reported),
            $this->resource->assigned_user_id !== null => PlanComponentDerivedStatus::Assigned,
            default => PlanComponentDerivedStatus::Unassigned,
        };
    }
}
