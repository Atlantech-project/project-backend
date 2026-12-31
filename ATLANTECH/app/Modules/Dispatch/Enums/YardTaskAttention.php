<?php

namespace App\Modules\Dispatch\Enums;

/**
 * Why an open yard task needs the terminal officer (P5-M4). Worked out when the list is read.
 *
 * @not-stored
 */
enum YardTaskAttention: string
{
    case Unassigned = 'UNASSIGNED';
    case SupervisorUnavailable = 'SUPERVISOR_UNAVAILABLE';
    case ShiftEnded = 'SHIFT_ENDED';
}
