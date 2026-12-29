<?php

namespace App\Modules\Recommendation;

use App\Modules\AiBridge\Events\AiResultHandled;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\Baplie\Events\BaplieFileActivated;
use App\Modules\Recommendation\Listeners\PublishEntryWindowReady;
use App\Modules\Recommendation\Listeners\PublishPart1RunFailed;
use App\Modules\Recommendation\Listeners\SubmitSolveOnBaplieActivated;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Recommendations: review, override and regeneration (P4).
 */
class RecommendationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(AiResultHandled::class, PublishEntryWindowReady::class);
        Event::listen(AiRunFailed::class, PublishPart1RunFailed::class);
        Event::listen(BaplieFileActivated::class, SubmitSolveOnBaplieActivated::class);
    }
}
