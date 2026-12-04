<?php

namespace App\Modules\AiBridge\Enums;

/**
 * `payload.reason` of a PART1_RUN job (CT-09).
 * Inside the AI job message (JSON in Redis), not a column, so not in the status vocabulary (CT-21).
 *
 * @not-stored
 */
enum Part1RunReason: string
{
    case CustomsApproval = 'CUSTOMS_APPROVAL';
    case Recompute = 'RECOMPUTE';
    case ManualData = 'MANUAL_DATA';
    case Reopen = 'REOPEN';
}
