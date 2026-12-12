<?php

namespace App\Modules\AiBridge\Console;

use App\Modules\AiBridge\Services\QueuedRunResender;
use App\Modules\AiBridge\Services\StaleRunSweeper;
use Illuminate\Console\Command;

/**
 * The AI run sweeper (P3-I2), scheduled every thirty seconds in routes/console.php.
 */
class SweepAiRuns extends Command
{
    protected $signature = 'ai:sweep-runs';

    protected $description = 'Fail stale RUNNING AI runs, then send again the QUEUED runs whose message was lost';

    public function handle(StaleRunSweeper $stale, QueuedRunResender $resender): int
    {
        // Stale first: it needs only the database, so a Redis outage does not stop it.
        $failed = $stale->sweep();
        $sent = $resender->resend();

        $this->info("Stale runs failed: {$failed}. Jobs sent again: {$sent}.");

        return self::SUCCESS;
    }
}
