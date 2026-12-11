<?php

namespace App\Modules\Baplie;

use App\Modules\AiBridge\Completion\CompletionHandlers;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\Baplie\Completion\BaplieParseCompletionHandler;
use App\Modules\Baplie\Events\BaplieParseFinished;
use App\Modules\Baplie\Listeners\PublishBaplieParsed;
use App\Modules\Baplie\Listeners\PublishBaplieRunFailed;
use App\Modules\Baplie\Services\ActiveManifestCompleteness;
use App\Modules\Shared\Support\ManifestCompletenessCheck;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * BAPLIE: upload, request matching, diagnostics, correction and withdraw (P3).
 */
class BaplieServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ManifestCompletenessCheck::class, ActiveManifestCompleteness::class);
    }

    public function boot(): void
    {
        $this->app->make(CompletionHandlers::class)->register(CompletionJobType::BaplieParse, BaplieParseCompletionHandler::class);

        Event::listen(BaplieParseFinished::class, PublishBaplieParsed::class);
        Event::listen(AiRunFailed::class, PublishBaplieRunFailed::class);
    }
}
