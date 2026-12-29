<?php

namespace App\Modules\Execution\Enums;

/**
 * The `system_label` of a field task (CT-07 section 4, DEC-58). `task_labels.label` holds the first two; `CANCELLED` follows from the plan.
 */
enum TaskLabel: string
{
    case Updated = 'UPDATED';
    case Overridden = 'OVERRIDDEN';
    case Cancelled = 'CANCELLED';
}
