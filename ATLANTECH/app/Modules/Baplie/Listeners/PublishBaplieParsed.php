<?php

namespace App\Modules\Baplie\Listeners;

use App\Modules\Baplie\Events\BaplieParseFinished;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SsePublisher;

/**
 * `BAPLIE_PARSED` to port staff when a parse finishes with an outcome (CT-05 §5, `contracts/realtime-sse.md:59`, FR-BQ-09).
 */
class PublishBaplieParsed
{
    public function __construct(private readonly SsePublisher $publisher) {}

    public function handle(BaplieParseFinished $event): void
    {
        $this->publisher->publish(SseEvent::forType(
            SseEventType::BaplieParsed,
            'baplie_file',
            $event->baplieFileId,
            ['berthing_request_id' => $event->berthingRequestId, 'outcome' => $event->outcome->value],
            $this->terminalOf($event->berthingRequestId),
        ));
    }

    private function terminalOf(int $berthingRequestId): ?int
    {
        $terminalId = BerthingRequest::query()->whereKey($berthingRequestId)->value('requested_terminal_id');

        return $terminalId === null ? null : (int) $terminalId;
    }
}
