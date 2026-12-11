<?php

namespace App\Modules\Baplie\Events;

use App\Modules\Baplie\Enums\BaplieParseRunOutcome;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A BAPLIE parse finished with an outcome (PARSED, QUARANTINED or REJECTED). P3-I4 turns it into the SSE event
 * `BAPLIE_PARSED` (CT-05, `contracts/realtime-sse.md:59`). A technical failure is `AiRunFailed` instead.
 */
final class BaplieParseFinished implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $baplieFileId,
        public readonly int $berthingRequestId,
        public readonly BaplieParseRunOutcome $outcome,
    ) {}
}
