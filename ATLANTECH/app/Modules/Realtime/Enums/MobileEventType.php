<?php

namespace App\Modules\Realtime\Enums;

/**
 * The mobile WebSocket events (CT-06 §2, `contracts/realtime-mobile.md`).
 *
 * @not-stored
 */
enum MobileEventType: string
{
    case TaskUpdated = 'TASK_UPDATED';
    case NotificationCreated = 'NOTIFICATION_CREATED';

    /**
     * The `entity` that `entity_id` belongs to.
     */
    public function entity(): string
    {
        return match ($this) {
            self::TaskUpdated => 'plan_component',
            self::NotificationCreated => 'notification',
        };
    }
}
