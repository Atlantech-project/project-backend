<?php

namespace App\Modules\AiBridge\Mock;

use RuntimeException;

/**
 * The guarded final update of a run touched no row: the Backend replaced the run or the sweeper marked it FAILED, so the
 * worker rolls back everything and sends nothing (CT-08 §6 step 6, DEC-08).
 */
class RunNoLongerRunning extends RuntimeException
{
    public static function forRun(string $table, int $runId): self
    {
        return new self("Run {$table}#{$runId} is no longer RUNNING.");
    }
}
