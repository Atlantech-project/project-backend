<?php

namespace App\Modules\Realtime\Mobile;

use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one entry point for events to the mobile app (CT-06). Call it after the commit, from a listener of a
 * `ShouldDispatchAfterCommit` event. It sends at once, not through a queue: the port server runs no Laravel queue worker, and
 * the caller learns the result.
 */
class MobilePublisher
{
    public function __construct(private readonly BroadcastFactory $broadcasting) {}

    /**
     * True when the server took the event, whether or not a tablet is connected; false when it could not be sent, which is
     * logged and never thrown, because the user's write is already saved (FR-DP-05).
     */
    public function publish(MobileEvent $event): bool
    {
        try {
            $this->broadcasting->connection()->broadcast([MobileSocket::channelOf($event->userId)], MobileSocket::EVENT_NAME, $event->data());

            return true;
        } catch (Throwable $exception) {
            Log::warning('Mobile event not sent', [
                'event_id' => $event->id,
                'type' => $event->type->value,
                'entity_id' => $event->entityId,
                'user_id' => $event->userId,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
