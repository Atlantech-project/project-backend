<?php

namespace App\Modules\AiBridge\Services;

use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Models\AiJobDispatch;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * The re-send half of the sweeper (DEC-11): sends a job again when its run is still QUEUED, its last send is older than
 * `ai.requeue_after_seconds`, and its last message is no longer in the queue, so no worker has it and none claimed it (Q2).
 */
class QueuedRunResender
{
    public function __construct(private readonly AiRunDispatcher $dispatcher) {}

    /**
     * @return int Messages sent again.
     */
    public function resend(): int
    {
        $cutoff = now()->subSeconds((int) config('ai.requeue_after_seconds'));
        $limit = (int) config('ai.sweep_batch_size');
        $sent = 0;

        foreach (RunJobType::cases() as $type) {
            foreach ($this->due($type, $cutoff)->lazyById(100) as $dispatch) {
                if ($sent >= $limit) {
                    return $sent;
                }

                if ($this->isStillInQueue($dispatch) || ! $this->claim($dispatch, $cutoff)) {
                    continue;
                }

                if ($this->dispatcher->send($dispatch->id)) {
                    $sent++;
                    Log::info('A QUEUED AI run was sent again.', [
                        'job_type' => $type->value,
                        'run_id' => $dispatch->run_id,
                        'send_count' => $dispatch->send_count + 1,
                    ]);
                }
            }
        }

        return $sent;
    }

    /**
     * Dispatches of one job type that are old enough and whose run row is still QUEUED (CT-08 §5 rule 3).
     *
     * @return Builder<AiJobDispatch>
     */
    private function due(RunJobType $type, CarbonInterface $cutoff): Builder
    {
        $runTable = $type->runTable();

        return AiJobDispatch::query()
            ->where('job_type', $type)
            ->whereNull('abandoned_at')
            ->where(fn (Builder $age) => $age
                ->where('last_sent_at', '<', $cutoff)
                ->orWhere(fn (Builder $neverSent) => $neverSent->whereNull('last_sent_at')->where('created_at', '<', $cutoff)))
            ->whereExists(fn ($run) => $run->from($runTable)
                ->whereColumn("{$runTable}.id", 'ai_job_dispatches.run_id')
                ->where("{$runTable}.status", 'QUEUED'));
    }

    private function isStillInQueue(AiJobDispatch $dispatch): bool
    {
        if ($dispatch->last_envelope === null) {
            return false;
        }

        return is_int(Redis::connection('ai')->lpos($dispatch->job_type->jobType()->queue(), $dispatch->last_envelope));
    }

    /**
     * Take the dispatch for this sweep with one conditional UPDATE: it matches only while the dispatch is still due, so of
     * two sweeps running at once only one sends it.
     */
    private function claim(AiJobDispatch $dispatch, CarbonInterface $cutoff): bool
    {
        return $this->due($dispatch->job_type, $cutoff)
            ->whereKey($dispatch->id)
            ->update(['last_sent_at' => now()]) === 1;
    }
}
