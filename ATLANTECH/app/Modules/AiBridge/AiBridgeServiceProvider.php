<?php

namespace App\Modules\AiBridge;

use App\Modules\AiBridge\Completion\CompletionHandlers;
use App\Modules\AiBridge\Completion\CompletionValidator;
use App\Modules\AiBridge\Completion\ValidationCompletionHandler;
use App\Modules\AiBridge\Console\ConsumeAiResults;
use App\Modules\AiBridge\Console\CreateWorkerAccounts;
use App\Modules\AiBridge\Console\GenerateContractsSchema;
use App\Modules\AiBridge\Console\PollAiResults;
use App\Modules\AiBridge\Console\RunMockWorker;
use App\Modules\AiBridge\Console\SweepAiRuns;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Mock\CompletionSender;
use App\Modules\AiBridge\Mock\MockConnection;
use App\Modules\AiBridge\Mock\MockWorker;
use App\Modules\AiBridge\Mock\ScenarioResolver;
use App\Modules\AiBridge\Mock\Writers\MockResultWriter;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Publishing\EnvelopeValidator;
use Illuminate\Support\ServiceProvider;

/**
 * AI bridge: job publisher (JSON envelope v1 on an unprefixed Redis connection), run rows, completion consumer and mock workers (P3).
 */
class AiBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(EnvelopeValidator::class);
        $this->app->singleton(AiJobPublisher::class);
        $this->app->singleton(CompletionValidator::class);
        $this->app->singleton(CompletionHandlers::class);
        $this->app->bind(MockWorker::class, fn ($app): MockWorker => new MockWorker(
            $app->make(EnvelopeValidator::class),
            $app->make(ScenarioResolver::class),
            $app->make(CompletionSender::class),
            $app->make(MockConnection::class),
            array_map(fn (string $writer): MockResultWriter => $app->make($writer), MockWorker::WRITERS),
        ));
    }

    public function boot(): void
    {
        $this->app->make(CompletionHandlers::class)->register(CompletionJobType::Validation, ValidationCompletionHandler::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ConsumeAiResults::class, CreateWorkerAccounts::class, GenerateContractsSchema::class, PollAiResults::class, RunMockWorker::class, SweepAiRuns::class]);
        }
    }
}
