<?php

namespace App\Modules\AiBridge\Events;

use App\Modules\AiBridge\Completion\CompletionSource;
use App\Modules\AiBridge\Enums\RunJobType;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A run ended FAILED (or ERROR for a solve), reported by its worker or marked by the stale sweep (`error_category`
 * TIMEOUT, AIBD-039). P3-I4 turns it into the SSE event `RUN_FAILED` (CT-05, `contracts/realtime-sse.md:72`), so the
 * screen shows the failure and its retry action.
 */
final class AiRunFailed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly RunJobType $runType,
        public readonly int $runId,
        public readonly ?string $errorCategory,
        public readonly CompletionSource $source,
    ) {}
}
