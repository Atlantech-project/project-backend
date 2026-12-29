<?php

namespace App\Modules\Execution\Enums;

/**
 * `sync_event_logs.reason_code`: why a sync event was rejected (CT-07 section 3). A new code is a minor version of the
 * contract.
 */
enum SyncEventReason: string
{
    case PlanCancelled = 'PLAN_CANCELLED';
    case IllegalTransition = 'ILLEGAL_TRANSITION';
    case NotAssigned = 'NOT_ASSIGNED';
    case NotFound = 'NOT_FOUND';
    case InvalidEvent = 'INVALID_EVENT';
}
