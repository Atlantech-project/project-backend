<?php

namespace App\Modules\Berthing;

use App\Modules\Berthing\Events\BerthingRequestStatusChanged;
use App\Modules\Berthing\Listeners\PublishRequestStatusChanged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Berthing requests: creation, SM-4 life cycle and customs approval (P3).
 */
class BerthingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(BerthingRequestStatusChanged::class, PublishRequestStatusChanged::class);
    }
}
