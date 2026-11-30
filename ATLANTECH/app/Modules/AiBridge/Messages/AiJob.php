<?php

namespace App\Modules\AiBridge\Messages;

use App\Modules\AiBridge\Enums\AiJobType;

/**
 * One job for an AI worker, before the publisher wraps it in the envelope (CT-08 §3).
 * Built by the message classes next to it; `runId` is null only for VALIDATION.
 */
final readonly class AiJob
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public AiJobType $jobType,
        public ?int $runId,
        public ?int $triggeredByUserId,
        public array $payload,
    ) {}
}
