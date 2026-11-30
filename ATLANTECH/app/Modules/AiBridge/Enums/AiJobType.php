<?php

namespace App\Modules\AiBridge\Enums;

/**
 * `job_type` of the AI job envelope and the Redis list each type is pushed to (CT-08 §2).
 * Inside the AI job message (JSON in Redis), not a column, so not in the status vocabulary (CT-21).
 *
 * @not-stored
 */
enum AiJobType: string
{
    case Part1Run = 'PART1_RUN';
    case Part2Solve = 'PART2_SOLVE';
    case YardPlacement = 'YARD_PLACEMENT';
    case BaplieParse = 'BAPLIE_PARSE';
    case Validation = 'VALIDATION';

    public function queue(): string
    {
        return match ($this) {
            self::Part1Run => 'queue:part1',
            self::Part2Solve => 'queue:part2',
            self::YardPlacement => 'queue:yard',
            self::BaplieParse => 'queue:edi',
            self::Validation => 'queue:validate',
        };
    }
}
