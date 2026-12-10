<?php

namespace App\Modules\AiBridge\Console;

use App\Modules\AiBridge\Completion\ResultPoller;
use Illuminate\Console\Command;

/**
 * The completion poller (P3-I3), scheduled every thirty seconds in routes/console.php.
 */
class PollAiResults extends Command
{
    protected $signature = 'ai:poll-results';

    protected $description = 'Handle finished AI runs and drift rows whose completion message never arrived';

    public function handle(ResultPoller $poller): int
    {
        $handled = $poller->poll();

        $this->info("Completions handled: {$handled}.");

        return self::SUCCESS;
    }
}
