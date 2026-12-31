<?php

namespace App\Modules\Dispatch;

use App\Modules\Dispatch\Console\AssignFromRoster;
use App\Modules\Dispatch\Events\TaskAssigned;
use App\Modules\Dispatch\Listeners\PublishAssignmentChanged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Dispatch: assigning the pilot, tug master, tug and yard supervisor (P5).
 */
class DispatchServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(TaskAssigned::class, PublishAssignmentChanged::class);

        if ($this->app->runningInConsole()) {
            $this->commands([AssignFromRoster::class]);
        }
    }
}
