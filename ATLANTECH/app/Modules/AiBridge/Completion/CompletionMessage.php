<?php

namespace App\Modules\AiBridge\Completion;

use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Enums\RunJobType;

/**
 * One completion to handle: a validated C-06 message, or what the poller knows about a finished run or a drift row.
 * Handlers trust the database, not this message: the run row says how the run ended (`RunOutcome`).
 */
final readonly class CompletionMessage
{
    /**
     * @param  array<string, mixed>  $body  The decoded C-06 for a MESSAGE; for a POLLER completion only the fields the poller knows.
     */
    public function __construct(
        public CompletionJobType $jobType,
        public ?int $runId,
        public ?string $jobId,
        public CompletionSource $source,
        public array $body = [],
    ) {}

    public static function forRun(RunJobType $type, int $runId): self
    {
        return new self(CompletionJobType::fromRunJobType($type), $runId, null, CompletionSource::Poller);
    }

    public static function forDrift(int $driftMeasurementId): self
    {
        return new self(CompletionJobType::Part3Evaluation, null, null, CompletionSource::Poller, [
            'outcome' => 'DRIFT_DETECTED',
            'drift_measurement_ids' => [$driftMeasurementId],
        ]);
    }

    public function field(string $name): mixed
    {
        return $this->body[$name] ?? null;
    }

    /**
     * @return array{job_type: string, run_id: int|null, job_id: string|null, source: string}
     */
    public function logContext(): array
    {
        return [
            'job_type' => $this->jobType->value,
            'run_id' => $this->runId,
            'job_id' => $this->jobId,
            'source' => $this->source->value,
        ];
    }
}
