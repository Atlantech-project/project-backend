<?php

namespace App\Modules\AiBridge\Mock;

use App\Modules\AiBridge\Enums\AiJobType;

/**
 * A job a mock worker took from its queue, after the envelope passed validation (CT-08 §3).
 */
final readonly class MockJob
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public AiJobType $type,
        public string $jobId,
        public ?int $runId,
        public array $payload,
    ) {}
}
