<?php

namespace App\Modules\Realtime\Enums;

/**
 * The web SSE events and who receives each (CT-05 §4, §5, `contracts/realtime-sse.md:41-73`). Roles are their SQL values,
 * because `Realtime` may use only the shared kernel; a unit test checks each one against `Access\Enums\Role`.
 *
 * @not-stored
 */
enum SseEventType: string
{
    /**
     * CT-05 §4 "Office".
     */
    public const array OFFICE = [
        'PORT_GM', 'PORT_STAFF', 'PILOTAGE_MANAGER', 'PILOTAGE_OFFICER', 'TUG_MANAGER', 'TUG_OFFICER', 'TERMINAL_ADMIN', 'TERMINAL_OFFICER',
    ];

    /**
     * CT-05 §4 "Dispatch". The terminal roles were added with P5-M4 and see only their own terminal.
     */
    public const array DISPATCH = [
        'PORT_STAFF', 'PILOTAGE_MANAGER', 'PILOTAGE_OFFICER', 'TUG_MANAGER', 'TUG_OFFICER', 'TERMINAL_ADMIN', 'TERMINAL_OFFICER',
    ];

    case RequestStatusChanged = 'REQUEST_STATUS_CHANGED';
    case BaplieParsed = 'BAPLIE_PARSED';
    case EntryWindowReady = 'ENTRY_WINDOW_READY';
    case RecommendationReady = 'RECOMMENDATION_READY';
    case PlanConfirmed = 'PLAN_CONFIRMED';
    case PlanCancelled = 'PLAN_CANCELLED';
    case AssignmentChanged = 'ASSIGNMENT_CHANGED';
    case NotificationCreated = 'NOTIFICATION_CREATED';
    case NotificationAcknowledged = 'NOTIFICATION_ACKNOWLEDGED';
    case DeviationDetected = 'DEVIATION_DETECTED';
    case ReplanProposed = 'REPLAN_PROPOSED';
    case YardRecommendationReady = 'YARD_RECOMMENDATION_READY';
    case YardRecommendationFailed = 'YARD_RECOMMENDATION_FAILED';
    case DriftAlert = 'DRIFT_ALERT';
    case RunFailed = 'RUN_FAILED';
    case Resync = 'RESYNC';

    /**
     * The roles that receive the event, or null for an event addressed to one user (`NOTIFICATION_*`) and for `RESYNC`,
     * which goes only to the reconnecting client and is never stored.
     *
     * @return list<string>|null
     */
    public function receiverRoles(): ?array
    {
        return match ($this) {
            self::RequestStatusChanged, self::PlanConfirmed, self::PlanCancelled => self::OFFICE,
            self::AssignmentChanged => self::DISPATCH,
            self::BaplieParsed, self::EntryWindowReady, self::RecommendationReady, self::DeviationDetected,
            self::ReplanProposed, self::RunFailed => ['PORT_STAFF'],
            self::YardRecommendationReady, self::YardRecommendationFailed => ['TERMINAL_OFFICER'],
            self::DriftAlert => ['PORT_GM'],
            self::NotificationCreated, self::NotificationAcknowledged, self::Resync => null,
        };
    }

    public function isAddressedToUser(): bool
    {
        return $this === self::NotificationCreated || $this === self::NotificationAcknowledged;
    }
}
