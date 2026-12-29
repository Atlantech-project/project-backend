<?php

namespace App\Modules\Realtime\Mobile;

use App\Modules\Realtime\Enums\MobileEventType;
use Illuminate\Support\Str;

/**
 * One change to tell a user's tablets about (CT-06 §2). It carries ids only; the app reads the content with
 * `GET /api/v1/sync/changes`.
 */
final readonly class MobileEvent
{
    private function __construct(
        public string $id,
        public MobileEventType $type,
        public int $userId,
        public int $entityId,
    ) {}

    public static function taskUpdated(int $userId, int $planComponentId): self
    {
        return self::make(MobileEventType::TaskUpdated, $userId, $planComponentId);
    }

    public static function notificationCreated(int $userId, int $notificationId): self
    {
        return self::make(MobileEventType::NotificationCreated, $userId, $notificationId);
    }

    /**
     * @return array{event_id: string, type: string, entity: string, entity_id: int}
     */
    public function data(): array
    {
        return [
            'event_id' => $this->id,
            'type' => $this->type->value,
            'entity' => $this->type->entity(),
            'entity_id' => $this->entityId,
        ];
    }

    /**
     * `event_id` is opaque to the app, which uses it only to ignore an event it has already seen.
     */
    private static function make(MobileEventType $type, int $userId, int $entityId): self
    {
        return new self('e-'.Str::ulid(), $type, $userId, $entityId);
    }
}
