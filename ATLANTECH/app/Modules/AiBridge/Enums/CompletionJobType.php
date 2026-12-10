<?php

namespace App\Modules\AiBridge\Enums;

/**
 * `job_type` of the C-06 completion message (CT-14): the five job types of the envelope plus `PART3_EVALUATION`, which
 * the Backend never sends (Part 3 runs on its own schedule) but receives. Inside the message only, not a column.
 *
 * @not-stored
 */
enum CompletionJobType: string
{
    case Part1Run = 'PART1_RUN';
    case Part2Solve = 'PART2_SOLVE';
    case YardPlacement = 'YARD_PLACEMENT';
    case BaplieParse = 'BAPLIE_PARSE';
    case Validation = 'VALIDATION';
    case Part3Evaluation = 'PART3_EVALUATION';

    public static function fromRunJobType(RunJobType $type): self
    {
        return self::from($type->value);
    }

    /**
     * The run type for the four jobs with a run row; null for VALIDATION and PART3_EVALUATION, which are de-duplicated by `job_id`.
     */
    public function runJobType(): ?RunJobType
    {
        return RunJobType::tryFrom($this->value);
    }
}
