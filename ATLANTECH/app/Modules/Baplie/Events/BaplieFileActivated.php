<?php

namespace App\Modules\Baplie\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A parsed BAPLIE file became the request's ACTIVE file (CT-12 step 5). Later tasks listen to it: the yard regeneration of a
 * recommendation that is not accepted yet (CT-11), and the NEW_REQUEST solve of a container vessel that waited for its
 * BAPLIE (CT-10). Listeners run only after the commit.
 */
final class BaplieFileActivated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $baplieFileId,
        public readonly int $berthingRequestId,
        public readonly ?int $replacedBaplieFileId,
    ) {}
}
