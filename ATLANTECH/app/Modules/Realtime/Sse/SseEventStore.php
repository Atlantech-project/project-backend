<?php

namespace App\Modules\Realtime\Sse;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;

/**
 * The short-lived events store of DEC-05: one Redis stream that keeps the last `retention_seconds` of events (CT-05 §3).
 * The stream entry id is the SSE `id`, so a `Last-Event-ID` points straight at an entry.
 */
class SseEventStore
{
    private const string ID_PATTERN = '/^\d+-\d+$/';

    public function __construct(private readonly RedisFactory $redis) {}

    /**
     * Adds the event and trims entries older than the retention. Returns the new entry id.
     */
    public function append(SseEvent $event): string
    {
        $id = $this->connection()->xadd($this->key(), '*', [
            'event' => $event->type->value,
            'data' => json_encode($event->data(), JSON_THROW_ON_ERROR),
            'audience' => json_encode($event->audience->toArray(), JSON_THROW_ON_ERROR),
        ]);

        $this->connection()->xtrim($this->key(), (string) $this->oldestKeptMs(), true, true);

        return $id;
    }

    /**
     * The events after `$lastEventId`, oldest first, or null when the client must get `RESYNC`: the id is malformed, is not
     * in the stream (older than the retention, unknown, or lost with Redis), or the stream is empty.
     *
     * @return list<SseStreamEntry>|null
     */
    public function replayAfter(string $lastEventId): ?array
    {
        if (preg_match(self::ID_PATTERN, $lastEventId) !== 1 || (int) explode('-', $lastEventId)[0] < $this->oldestKeptMs()) {
            return null;
        }

        if ($this->connection()->xrange($this->key(), $lastEventId, $lastEventId) === []) {
            return null;
        }

        return $this->entries($this->connection()->xrange($this->key(), '('.$lastEventId, '+'));
    }

    /**
     * Waits up to `$blockMs` for events after `$cursor` and returns them, oldest first; an empty list when none came.
     *
     * @return list<SseStreamEntry>
     */
    public function wait(string $cursor, int $blockMs, int $count = 100): array
    {
        $result = $this->connection()->xread([$this->key() => $cursor], $count, max(1, $blockMs));

        return is_array($result) && $result !== [] ? $this->entries(reset($result)) : [];
    }

    /**
     * The id of the newest entry, or `0-0` when the stream is empty, so a later `wait()` returns every new event.
     */
    public function lastId(): string
    {
        $newest = $this->connection()->xrevrange($this->key(), '+', '-', 1);

        return is_array($newest) && $newest !== [] ? (string) array_key_first($newest) : '0-0';
    }

    /**
     * @param  array<string, array<string, string>>|false  $raw
     * @return list<SseStreamEntry>
     */
    private function entries(array|false $raw): array
    {
        $entries = [];

        foreach ($raw ?: [] as $id => $fields) {
            $entries[] = SseStreamEntry::fromFields((string) $id, $fields);
        }

        return $entries;
    }

    /**
     * The trim is approximate (`MINID ~`, cheap for Redis), so entries may live a little longer; the retention itself is
     * exact because `replayAfter()` also checks the age of the id.
     */
    private function oldestKeptMs(): int
    {
        return (int) floor(microtime(true) * 1000) - config('realtime.retention_seconds') * 1000;
    }

    private function connection(): Connection
    {
        return $this->redis->connection(config('realtime.redis_connection'));
    }

    private function key(): string
    {
        return config('realtime.stream_key');
    }
}
