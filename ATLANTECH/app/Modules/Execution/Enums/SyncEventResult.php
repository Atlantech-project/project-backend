<?php

namespace App\Modules\Execution\Enums;

/**
 * `sync_event_logs.result`: the answer to one mobile sync event (CT-07 section 3).
 */
enum SyncEventResult: string
{
    case Applied = 'APPLIED';
    case Duplicate = 'DUPLICATE';
    case Rejected = 'REJECTED';
}
