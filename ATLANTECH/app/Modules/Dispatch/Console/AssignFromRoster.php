<?php

namespace App\Modules\Dispatch\Console;

use App\Modules\Dispatch\Services\RosterAssignment;
use Illuminate\Console\Command;

/**
 * Assigns the yard tasks that the supervisor roster decides (P5-M5).
 */
class AssignFromRoster extends Command
{
    protected $signature = 'terminal-ops:assign-from-roster';

    protected $description = 'Put the only supervisor on shift on each open yard task (P5-M5)';

    public function handle(RosterAssignment $roster): int
    {
        ['assigned' => $assigned, 'failed' => $failed] = $roster->run();
        $this->info("Assigned {$assigned} yard tasks, {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
