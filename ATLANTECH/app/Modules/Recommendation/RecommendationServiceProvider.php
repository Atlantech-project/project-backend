<?php

namespace App\Modules\Recommendation;

use App\Modules\AiBridge\Completion\CompletionHandlers;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Events\AiResultHandled;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\Recommendation\Completion\Part1CompletionHandler;
use App\Modules\Recommendation\Listeners\PublishEntryWindowReady;
use App\Modules\Recommendation\Listeners\PublishPart1RunFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Recommendations: review, override and regeneration (P4).
 */
class RecommendationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(CompletionHandlers::class)->register(CompletionJobType::Part1Run, Part1CompletionHandler::class);

        Event::listen(AiResultHandled::class, PublishEntryWindowReady::class);
        Event::listen(AiRunFailed::class, PublishPart1RunFailed::class);
    }
}
