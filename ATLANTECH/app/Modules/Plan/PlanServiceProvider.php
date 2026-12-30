<?php

namespace App\Modules\Plan;

use App\Modules\Plan\Events\OperationalPlanConfirmed;
use App\Modules\Plan\Listeners\PublishPlanConfirmed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Operational plans: confirm, cancel and delay re-plan (P4, P5).
 */
class PlanServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(OperationalPlanConfirmed::class, PublishPlanConfirmed::class);
    }
}
