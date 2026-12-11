<?php

namespace App\Modules\Realtime\Sse;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one entry point for domain listeners (CT-05 §1). Listeners run after the commit, so a Redis failure here must not
 * fail the user's write: it is logged, and the client recovers with `RESYNC` on its next reconnect (DEC-11, Q9).
 */
class SsePublisher
{
    public function __construct(private readonly SseEventStore $store) {}

    public function publish(SseEvent $event): ?string
    {
        try {
            return $this->store->append($event);
        } catch (Throwable $exception) {
            Log::warning('SSE event not stored', [
                'event' => $event->type->value,
                'entity' => $event->entity,
                'id' => $event->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
