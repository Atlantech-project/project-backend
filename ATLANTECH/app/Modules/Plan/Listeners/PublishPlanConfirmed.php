<?php

namespace App\Modules\Plan\Listeners;

use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Plan\Events\OperationalPlanConfirmed;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SsePublisher;

/**
 * `PLAN_CONFIRMED` to the office of the request's terminal (CT-05 §5, `contracts/realtime-sse.md:62`).
 */
class PublishPlanConfirmed
{
    public function __construct(private readonly SsePublisher $publisher) {}

    public function handle(OperationalPlanConfirmed $event): void
    {
        $terminalId = BerthingRequest::query()->whereKey($event->berthingRequestId)->value('requested_terminal_id');

        if ($terminalId === null) {
            return;
        }

        $this->publisher->publish(SseEvent::forType(
            SseEventType::PlanConfirmed,
            'operational_plan',
            $event->operationalPlanId,
            ['berthing_request_id' => $event->berthingRequestId],
            (int) $terminalId,
        ));
    }
}
