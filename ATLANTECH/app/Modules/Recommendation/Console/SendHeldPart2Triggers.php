<?php

namespace App\Modules\Recommendation\Console;

use App\Modules\Recommendation\Services\Part2TriggerInbox;
use Illuminate\Console\Command;

/**
 * The safety net of the Part 2 trigger inbox (P4-K1), scheduled every thirty seconds in routes/console.php: triggers are
 * normally sent right after a commit, and stay held when that send fails.
 */
class SendHeldPart2Triggers extends Command
{
    protected $signature = 'ai:send-held-triggers';

    protected $description = 'Send the held Part 2 triggers as one solve when no solve is active';

    public function handle(Part2TriggerInbox $inbox): int
    {
        $run = $inbox->sendHeld();

        $this->info($run === null ? 'No solve was sent.' : "Solver run {$run->id} was sent.");

        return self::SUCCESS;
    }
}
