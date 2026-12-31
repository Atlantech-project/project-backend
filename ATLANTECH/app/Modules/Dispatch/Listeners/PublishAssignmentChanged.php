<?php

namespace App\Modules\Dispatch\Listeners;

use App\Modules\Dispatch\Events\TaskAssigned;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SsePublisher;

/**
 * `ASSIGNMENT_CHANGED` to the dispatch roles (CT-05 §5). The terminal roles among them get only the plans of their own terminal.
 */
class PublishAssignmentChanged
{
    public function __construct(private readonly SsePublisher $publisher) {}

    public function handle(TaskAssigned $event): void
    {
        $component = PlanComponent::query()->with('operationalPlan.berthingRequest')->find($event->planComponentId);
        $terminalId = $component?->terminal_id ?? $component?->operationalPlan->berthingRequest->requested_terminal_id;

        if ($terminalId === null) {
            return;
        }

        $this->publisher->publish(SseEvent::forType(
            SseEventType::AssignmentChanged,
            'plan_component',
            $component->id,
            ['operational_plan_id' => $component->operational_plan_id, 'component_type' => $component->component_type->value],
            (int) $terminalId,
        ));
    }
}
