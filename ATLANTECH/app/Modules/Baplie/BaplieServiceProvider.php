<?php

namespace App\Modules\Baplie;

use App\Modules\AiBridge\Completion\CompletionHandlers;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\Baplie\Completion\BaplieParseCompletionHandler;
use Illuminate\Support\ServiceProvider;

/**
 * BAPLIE: upload, request matching, diagnostics, correction and withdraw (P3).
 */
class BaplieServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(CompletionHandlers::class)->register(CompletionJobType::BaplieParse, BaplieParseCompletionHandler::class);
    }
}
