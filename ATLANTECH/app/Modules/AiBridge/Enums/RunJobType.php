<?php

namespace App\Modules\AiBridge\Enums;

/**
 * The job types that have a run row (every type but VALIDATION, CT-08 §3), with the table of that run row.
 * The values of `ai_job_dispatches.job_type`.
 */
enum RunJobType: string
{
    case Part1Run = 'PART1_RUN';
    case Part2Solve = 'PART2_SOLVE';
    case YardPlacement = 'YARD_PLACEMENT';
    case BaplieParse = 'BAPLIE_PARSE';

    public static function fromJobType(AiJobType $jobType): ?self
    {
        return self::tryFrom($jobType->value);
    }

    public function jobType(): AiJobType
    {
        return AiJobType::from($this->value);
    }

    /**
     * The run table, as CT-08 §2 names it for the job type.
     */
    public function runTable(): string
    {
        return match ($this) {
            self::Part1Run => 'part1_runs',
            self::Part2Solve => 'solver_runs',
            self::YardPlacement => 'yard_runs',
            self::BaplieParse => 'baplie_parse_runs',
        };
    }
}
