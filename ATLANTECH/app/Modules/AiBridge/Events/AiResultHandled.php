<?php

namespace App\Modules\AiBridge\Events;

use App\Modules\AiBridge\Completion\CompletionSource;
use App\Modules\AiBridge\Enums\CompletionJobType;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An AI completion was claimed and handled (P3-I3, CT-14). Dispatched inside the router's transaction; listeners run only
 * after the commit. P3-I4 and the per-type tasks listen to it.
 */
final class AiResultHandled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly CompletionJobType $jobType,
        public readonly ?int $runId,
        public readonly ?string $jobId,
        public readonly CompletionSource $source,
        public readonly ?string $runStatus,
        public readonly ?string $outcome,
    ) {}
}
