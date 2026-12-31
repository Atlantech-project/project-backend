<?php

namespace App\Modules\Recommendation;

use App\Modules\AiBridge\Completion\CompletionHandlers;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Events\AiResultHandled;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\Baplie\Events\BaplieFileActivated;
use App\Modules\Recommendation\Completion\Part1CompletionHandler;
use App\Modules\Recommendation\Completion\Part2SolveCompletionHandler;
use App\Modules\Recommendation\Console\SendHeldPart2Triggers;
use App\Modules\Recommendation\Events\Part2RequestResolved;
use App\Modules\Recommendation\Listeners\PublishEntryWindowReady;
use App\Modules\Recommendation\Listeners\PublishPart1RunFailed;
use App\Modules\Recommendation\Listeners\PublishPart2Result;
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
        $this->app->make(CompletionHandlers::class)->register(CompletionJobType::Part1Run, Part1CompletionHandler::class);
        $this->app->make(CompletionHandlers::class)->register(CompletionJobType::Part2Solve, Part2SolveCompletionHandler::class);

        Event::listen(AiResultHandled::class, PublishEntryWindowReady::class);
        Event::listen(AiRunFailed::class, PublishPart1RunFailed::class);
        Event::listen(Part2RequestResolved::class, PublishPart2Result::class);
        Event::listen(BaplieFileActivated::class, SubmitSolveOnBaplieActivated::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SendHeldPart2Triggers::class]);
        }
    }
}
