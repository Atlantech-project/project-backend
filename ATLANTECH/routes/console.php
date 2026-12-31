<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// P3-I2. The overlap lock expires after 5 minutes, so a killed sweep does not stop the sweeper for a day.
Schedule::command('ai:sweep-runs')->everyThirtySeconds()->withoutOverlapping(5)->onOneServer();

// P3-I3. The completion poller: finished runs and drift rows whose C-06 never arrived (CT-14).
Schedule::command('ai:poll-results')->everyThirtySeconds()->withoutOverlapping(5)->onOneServer();

// P4-K1. The safety net of the Part 2 trigger inbox: triggers whose send after the commit failed (CT-10).
Schedule::command('ai:send-held-triggers')->everyThirtySeconds()->withoutOverlapping(5)->onOneServer();

// P5-O2 (DEC-63). Sync event log rows are kept 12 months.
Schedule::command('sync:purge-events')->daily()->onOneServer();

// P5-M5. Every minute, so a yard task gets the supervisor of a new shift within a minute of its start.
Schedule::command('terminal-ops:assign-from-roster')->everyMinute()->withoutOverlapping(5)->onOneServer();
