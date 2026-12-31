<?php

namespace App\Modules\AiBridge\Completion;

use App\Modules\AiBridge\Enums\RunJobType;

/**
 * How a run ended, read from its run row after the claim. Each run table says it with its own columns (CT-15): `part1_runs`
 * has no `error_category`, so it comes from the C-06 message when there is one. `solver_runs` has neither `error_category`
 * nor `outcome`: both are read from `result_detail` (CT-10) first, so the poller, which has no message, knows them too.
 */
final readonly class RunOutcome
{
    private const array FAILED_STATUSES = ['FAILED', 'ERROR'];

    private const string FIFO_FALLBACK = 'FIFO_FALLBACK';

    public function __construct(
        public string $runStatus,
        public ?string $outcome,
        public ?string $errorCategory,
    ) {}

    public static function of(RunJobType $type, object $row, CompletionMessage $completion): self
    {
        return match ($type) {
            RunJobType::Part1Run => new self($row->status, $row->outcome, $completion->field('error_category')),
            RunJobType::Part2Solve => self::ofSolve($row, $completion),
            RunJobType::YardPlacement, RunJobType::BaplieParse => new self($row->status, $row->outcome, $row->error_category),
        };
    }

    /**
     * A solve that ended in FIFO_FALLBACK did not fail: its run status is ERROR, but plans were written (CT-10, CT-14).
     */
    public function failed(): bool
    {
        return in_array($this->runStatus, self::FAILED_STATUSES, true) && $this->outcome !== self::FIFO_FALLBACK;
    }

    /**
     * The worker writes the category in `failure_reason`; the stale sweep writes it at the top level.
     */
    private static function ofSolve(object $row, CompletionMessage $completion): self
    {
        $detail = json_decode($row->result_detail ?? '', true);

        return new self(
            $row->status,
            data_get($detail, 'outcome') ?? $completion->field('outcome'),
            data_get($detail, 'failure_reason.error_category') ?? data_get($detail, 'error_category') ?? $completion->field('error_category'),
        );
    }
}
