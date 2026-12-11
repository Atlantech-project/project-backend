<?php

namespace App\Modules\Berthing\Listeners;

use App\Modules\Berthing\Events\BerthingRequestStatusChanged;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SsePublisher;

/**
 * `REQUEST_STATUS_CHANGED` to the office of the request's terminal (CT-05 §5, `contracts/realtime-sse.md:58`). Runs after the
 * transition's commit (P3-I4 step 8).
 */
class PublishRequestStatusChanged
{
    public function __construct(private readonly SsePublisher $publisher) {}

    public function handle(BerthingRequestStatusChanged $event): void
    {
        $terminalId = BerthingRequest::query()->whereKey($event->berthingRequestId)->value('requested_terminal_id');

        if ($terminalId === null) {
            return;
        }

        $this->publisher->publish(SseEvent::forType(
            SseEventType::RequestStatusChanged,
            'berthing_request',
            $event->berthingRequestId,
            ['status' => $event->to->value],
            (int) $terminalId,
        ));
    }
}
