<?php

namespace App\Modules\Execution\Services;

use App\Modules\Access\Models\User;
use App\Modules\Dispatch\Enums\NotificationLogRelatedEntityType;
use App\Modules\Dispatch\Models\NotificationLog;
use App\Modules\Execution\Models\SyncEventLog;
use App\Modules\Execution\Models\TaskLabelRecord;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Enums\ComponentType;
use Illuminate\Support\Facades\DB;

/**
 * The `task` display copy of the event history (CT-07 section 5), read when the history is asked for. Only for a
 * component that is or was the caller's, so a guessed id shows nothing of another user's work.
 */
class SyncHistory
{
    /**
     * @param  iterable<SyncEventLog>  $events
     * @return array<int, array<string, mixed>> Keyed by the event row id.
     */
    public function tasks(User $user, iterable $events): array
    {
        $events = collect($events);
        $notifications = NotificationLog::query()->where('user_id', $user->id)
            ->where('related_entity_type', NotificationLogRelatedEntityType::PlanComponent)
            ->whereIn('id', $events->map(fn (SyncEventLog $event) => $this->number($event, 'notification_id'))->filter())
            ->pluck('related_entity_id', 'id');
        $componentIds = $events->mapWithKeys(fn (SyncEventLog $event): array => [$event->id => match ($event->type) {
            'STATUS_UPDATE' => $this->number($event, 'plan_component_id'),
            'ACKNOWLEDGE' => $notifications->get($this->number($event, 'notification_id')),
            default => null,
        }])->filter();

        $labelled = TaskLabelRecord::query()->where('user_id', $user->id)->pluck('plan_component_id');
        $components = PlanComponent::query()->with(['operationalPlan.planComponents.berth'])
            ->whereIn('id', $componentIds->values())
            ->where(fn ($query) => $query->where('assigned_user_id', $user->id)->orWhereIn('id', $labelled))
            ->get()->keyBy('id');
        $requests = DB::table('berthing_requests as r')
            ->join('vessels as v', 'v.id', '=', 'r.vessel_id')
            ->leftJoin('terminals as t', 't.id', '=', 'r.requested_terminal_id')
            ->whereIn('r.id', $components->map(fn (PlanComponent $component) => $component->operationalPlan->berthing_request_id))
            ->get(['r.id', 'v.id as vessel_id', 'v.name as vessel_name', 'v.imo_number', 't.id as terminal_id', 't.name as terminal_name'])
            ->keyBy('id');

        return $componentIds->map(function (mixed $componentId) use ($components, $requests): ?array {
            $component = $components->get((int) $componentId);

            if ($component === null) {
                return null;
            }

            $request = $requests->get($component->operationalPlan->berthing_request_id);
            $berth = $component->operationalPlan->planComponents->firstWhere('component_type', ComponentType::Berth)?->berth;

            return [
                'id' => $component->id,
                'component_type' => $component->component_type->value,
                'vessel' => ['id' => (int) $request->vessel_id, 'name' => $request->vessel_name, 'imo_number' => $request->imo_number],
                'berth' => $berth === null ? null : ['id' => $berth->id, 'code' => $berth->code],
                'terminal' => $request->terminal_id === null ? null : ['id' => (int) $request->terminal_id, 'name' => $request->terminal_name],
            ];
        })->filter()->all();
    }

    private function number(SyncEventLog $event, string $key): ?int
    {
        $value = $event->payload[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
