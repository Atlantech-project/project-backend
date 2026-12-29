<?php

namespace App\Modules\Recommendation\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A Part 2 solve ended for one of its requests. With a recommendation it is ready for review. Without one, `errorCategory`
 * says why the run failed (CT-08), or is null when the run worked and found no plan for this request (P4-K1 Q4).
 */
final class Part2RequestResolved implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $solverRunId,
        public readonly int $berthingRequestId,
        public readonly ?int $recommendationId,
        public readonly ?string $errorCategory = null,
    ) {}
}
