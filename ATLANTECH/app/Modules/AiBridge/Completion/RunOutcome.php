<?php

namespace App\Modules\AiBridge\Completion;

use App\Modules\AiBridge\Enums\RunJobType;

/**
 * How a run ended, read from its run row after the claim. Each run table says it with its own columns (CT-15): `part1_runs`
 * has no `error_category` and `solver_runs` no `outcome`, so those come from the C-06 message when there is one.
 */
final readonly class RunOutcome
{
    private const array FAILED_STATUSES = ['FAILED', 'ERROR'];

    public function __construct(
        public string $runStatus,
        public ?string $outcome,
        public ?string $errorCategory,
    ) {}

    public static function of(RunJobType $type, object $row, CompletionMessage $completion): self
    {
        return match ($type) {
            RunJobType::Part1Run => new self($row->status, $row->outcome, $completion->field('error_category')),
            RunJobType::Part2Solve => new self(
                $row->status,
                $completion->field('outcome'),
                self::solverErrorCategory($row->result_detail) ?? $completion->field('error_category'),
            ),
            RunJobType::YardPlacement, RunJobType::BaplieParse => new self($row->status, $row->outcome, $row->error_category),
        };
    }

    public function failed(): bool
    {
        return in_array($this->runStatus, self::FAILED_STATUSES, true);
    }

    private static function solverErrorCategory(?string $resultDetail): ?string
    {
        if ($resultDetail === null) {
            return null;
        }

        $detail = json_decode($resultDetail, true);

        return is_array($detail) && is_string($detail['error_category'] ?? null) ? $detail['error_category'] : null;
    }
}
