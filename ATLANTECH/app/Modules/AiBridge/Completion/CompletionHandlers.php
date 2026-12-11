<?php

namespace App\Modules\AiBridge\Completion;

use App\Modules\AiBridge\Enums\CompletionJobType;
use LogicException;

/**
 * One handler slot per C-06 job type. The bridge uses only the shared kernel, so the domain modules register their
 * handlers here from their service providers instead of the bridge knowing them.
 */
class CompletionHandlers
{
    /**
     * @var array<string, class-string<CompletionHandler>>
     */
    private array $handlers = [];

    /**
     * @param  class-string<CompletionHandler>  $handler
     *
     * @throws LogicException When the job type already has a handler.
     */
    public function register(CompletionJobType $jobType, string $handler): void
    {
        if (isset($this->handlers[$jobType->value])) {
            throw new LogicException("{$jobType->value} already has a completion handler: {$this->handlers[$jobType->value]}.");
        }

        $this->handlers[$jobType->value] = $handler;
    }

    public function has(CompletionJobType $jobType): bool
    {
        return isset($this->handlers[$jobType->value]);
    }

    public function for(CompletionJobType $jobType): ?CompletionHandler
    {
        return $this->has($jobType) ? app($this->handlers[$jobType->value]) : null;
    }
}
