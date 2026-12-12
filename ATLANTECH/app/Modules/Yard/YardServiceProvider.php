<?php

namespace App\Modules\Yard;

use App\Modules\AiBridge\Completion\CompletionHandlers;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\Yard\Completion\YardPlacementCompletionHandler;
use App\Modules\Yard\Support\YardRouteBindings;
use Illuminate\Support\ServiceProvider;

/**
 * Yard: zones, blocks, slots, yard recommendation and the TOS hand-off (P6).
 */
class YardServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        YardRouteBindings::register();
        $this->app->make(CompletionHandlers::class)->register(CompletionJobType::YardPlacement, YardPlacementCompletionHandler::class);
    }
}
