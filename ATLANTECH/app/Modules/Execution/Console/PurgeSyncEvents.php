<?php

namespace App\Modules\Execution\Console;

use App\Modules\Execution\Models\SyncEventLog;
use Illuminate\Console\Command;

/**
 * Deletes sync event log rows older than 12 months (DEC-63).
 */
class PurgeSyncEvents extends Command
{
    private const int KEEP_MONTHS = 12;

    protected $signature = 'sync:purge-events';

    protected $description = 'Delete mobile sync event log rows older than 12 months.';

    public function handle(): int
    {
        $deleted = SyncEventLog::query()->where('received_at', '<', now()->subMonthsNoOverflow(self::KEEP_MONTHS))->delete();
        $this->info("Deleted {$deleted} sync events.");

        return self::SUCCESS;
    }
}
