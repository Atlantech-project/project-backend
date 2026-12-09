<?php

namespace App\Modules\AiBridge\Console;

use App\Modules\AiBridge\Mock\MockWorker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

/**
 * The mock AI workers (P3-I6, CT-19): take jobs from the AI queues and answer them like the real workers. Outside
 * `production` only.
 */
class RunMockWorker extends Command
{
    protected $signature = 'ai:mock-worker
        {--queue=* : A queue to serve (queue:part1, queue:part2, queue:yard, queue:edi, queue:validate); every queue when omitted}
        {--once : Handle one message and stop}
        {--timeout=2 : Seconds to wait for a message before looking again}';

    protected $description = 'Run mock AI workers that answer the AI queues (CT-19); refuses to start in production';

    public function handle(MockWorker $worker): int
    {
        if ($this->laravel->environment('production')) {
            $this->error('The mock workers do not run in production (CT-19 §1).');

            return self::FAILURE;
        }

        $queues = $this->option('queue') ?: $worker->queues();
        $unknown = array_diff($queues, $worker->queues());

        if ($unknown !== []) {
            $this->error('Unknown queue: '.implode(', ', $unknown).'. Choose from: '.implode(', ', $worker->queues()));

            return self::FAILURE;
        }

        $this->info('Mock workers listening on: '.implode(', ', $queues));

        do {
            $popped = Redis::connection('ai')->blpop($queues, (int) $this->option('timeout'));

            if (! is_array($popped) || count($popped) !== 2) {
                continue;
            }

            [$queue, $raw] = $popped;
            $result = $worker->process($queue, $raw);
            $this->line(now()->format('H:i:s')." {$queue}: {$result->value}");
        } while (! $this->option('once') || ! isset($result));

        return self::SUCCESS;
    }
}
