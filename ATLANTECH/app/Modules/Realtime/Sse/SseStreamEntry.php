<?php

namespace App\Modules\Realtime\Sse;

/**
 * One event as the store reads it back: the Redis stream id (the SSE `id`), the event name, the `data` JSON and its audience.
 */
final readonly class SseStreamEntry
{
    public function __construct(
        public string $id,
        public string $event,
        public string $data,
        public SseAudience $audience,
    ) {}

    /**
     * @param  array<string, string>  $fields  The fields `SseEventStore::append()` wrote.
     */
    public static function fromFields(string $id, array $fields): self
    {
        return new self(
            $id,
            $fields['event'] ?? '',
            $fields['data'] ?? '{}',
            SseAudience::fromArray(json_decode($fields['audience'] ?? '{}', true) ?: []),
        );
    }

    /**
     * The three lines of one SSE message, with the blank line that ends it.
     */
    public function toSse(): string
    {
        return "id: {$this->id}\nevent: {$this->event}\ndata: {$this->data}\n\n";
    }
}
