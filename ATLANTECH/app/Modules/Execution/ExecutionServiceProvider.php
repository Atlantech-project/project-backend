<?php

namespace App\Modules\Execution;

use App\Modules\Execution\Console\PurgeSyncEvents;
use App\Modules\Execution\Events\TaskChanged;
use App\Modules\Execution\Listeners\PublishTaskUpdated;
use App\Modules\Execution\Observers\PlanComponentObserver;
use App\Modules\Plan\Models\PlanComponent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Field execution: mobile sync events, status updates, clock-skew flag, deviations and delay re-plan triggers (P5).
 */
class ExecutionServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        PlanComponent::observe(PlanComponentObserver::class);
        Event::listen(TaskChanged::class, PublishTaskUpdated::class);

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeSyncEvents::class]);
        }
    }
}
