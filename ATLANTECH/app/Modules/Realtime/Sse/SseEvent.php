<?php

namespace App\Modules\Realtime\Sse;

use App\Modules\Realtime\Enums\SseEventType;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * One change to tell the dashboard about (CT-05 §5): the event name, the changed entity and its id, the extra fields of the
 * type, and who may receive it. It says only that something changed; the Frontend fetches the details over REST.
 */
final readonly class SseEvent
{
    /**
     * @param  array<string, scalar|null>  $extra  The type's extra fields, in CT-05 §5 order.
     */
    public function __construct(
        public SseEventType $type,
        public string $entity,
        public int $id,
        public array $extra,
        public SseAudience $audience,
        public CarbonImmutable $at,
    ) {
        if ($type === SseEventType::Resync) {
            throw new LogicException('RESYNC is written by the stream itself and is never published.');
        }
    }

    /**
     * An event for the receivers CT-05 gives its type, stamped now.
     *
     * @param  array<string, scalar|null>  $extra
     */
    public static function forType(SseEventType $type, string $entity, int $id, array $extra, ?int $terminalId): self
    {
        return new self($type, $entity, $id, $extra, SseAudience::forType($type, $terminalId), CarbonImmutable::now('UTC'));
    }

    /**
     * An event addressed to one user (`NOTIFICATION_*`), stamped now.
     *
     * @param  array<string, scalar|null>  $extra
     */
    public static function forUser(SseEventType $type, string $entity, int $id, array $extra, int $userId): self
    {
        return new self($type, $entity, $id, $extra, SseAudience::user($userId), CarbonImmutable::now('UTC'));
    }

    /**
     * The `data` line: `entity`, `id`, the extra fields, then `at` in UTC with microseconds (CT-05 §5, §6; CT-01 time format).
     *
     * @return array<string, scalar|null>
     */
    public function data(): array
    {
        return ['entity' => $this->entity, 'id' => $this->id, ...$this->extra, 'at' => self::formatTime($this->at)];
    }

    public static function formatTime(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d\TH:i:s.u\Z');
    }
}
