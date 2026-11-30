<?php

namespace App\Modules\AiBridge\Enums;

/**
 * `trigger_type` of a PART2_SOLVE job and of each entry in `payload.triggers` (CT-10).
 * Inside the AI job message (JSON in Redis), not a column, so not in the status vocabulary (CT-21).
 *
 * @not-stored
 */
enum Part2TriggerType: string
{
    case NewRequest = 'NEW_REQUEST';
    case Manual = 'MANUAL';
    case ResourceChange = 'RESOURCE_CHANGE';
    case Replan = 'REPLAN';

    /**
     * REPLAN > RESOURCE_CHANGE > MANUAL > NEW_REQUEST.
     */
    public function precedence(): int
    {
        return match ($this) {
            self::NewRequest => 1,
            self::Manual => 2,
            self::ResourceChange => 3,
            self::Replan => 4,
        };
    }
}
