<?php

namespace App\Modules\AiBridge\Console;

use App\Modules\AiBridge\Completion\CompletionRouter;
use App\Modules\AiBridge\Completion\CompletionValidator;
use App\Modules\AiBridge\Completion\InvalidCompletionMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * The completion consumer (P3-I3, DEC-01): reads C-06 messages from queue:ai-results with BLPOP and hands each to the
 * router. Runs under a supervisor (P6-R6) and exits after `--max-time`, so a fresh process replaces it.
 */
class ConsumeAiResults extends Command
{
    public const string QUEUE = 'queue:ai-results';

    private const int REDIS_RETRY_SECONDS = 1;

    protected $signature = 'ai:consume-results
        {--max-time= : Seconds before the process exits (default: config ai.consume_max_time_seconds)}
        {--max-messages=0 : Exit after this many messages (0 = no limit)}';

    protected $description = 'Read the AI completion messages from queue:ai-results and handle each one';

    private bool $stopping = false;

    public function handle(CompletionValidator $validator, CompletionRouter $router): int
    {
        if (extension_loaded('pcntl')) {
            $this->trap([SIGTERM, SIGINT], fn () => $this->stopping = true);
        }

        $deadline = now()->addSeconds((int) ($this->option('max-time') ?? config('ai.consume_max_time_seconds')));
        $limit = (int) $this->option('max-messages');
        $read = 0;

        while (! $this->stopping && now()->lessThan($deadline) && ($limit === 0 || $read < $limit)) {
            $message = $this->pop();

            if ($message === null) {
                continue;
            }

            $read++;
            $this->consume($message, $validator, $router);
        }

        $this->info("Messages read: {$read}.");

        return self::SUCCESS;
    }

    private function pop(): ?string
    {
        try {
            $item = Redis::connection('ai')->blpop(self::QUEUE, (int) config('ai.consume_block_seconds'));
        } catch (Throwable $exception) {
            Log::warning('queue:ai-results could not be read; trying again.', ['error' => $exception->getMessage()]);
            sleep(self::REDIS_RETRY_SECONDS);

            return null;
        }

        return is_array($item) ? $item[1] : null;
    }

    private function consume(string $message, CompletionValidator $validator, CompletionRouter $router): void
    {
        try {
            $completion = $validator->parse($message);
        } catch (InvalidCompletionMessage $exception) {
            Log::error('An invalid AI completion message was dropped.', [
                'error' => $exception->getMessage(),
                'message' => Str::limit($message, 1000),
            ]);

            return;
        }

        $router->route($completion);
    }
}
