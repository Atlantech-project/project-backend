<?php

namespace App\Modules\AiBridge\Completion;

use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Enums\RunJobType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The safety net of the completion consumer (CT-14, DEC-01): finished runs nobody handled, because their C-06 was lost or
 * because the stale sweep failed them, and drift rows nobody notified, go through the router as if their C-06 had arrived.
 * A run is taken only after the grace period, so the consumer normally handles it first.
 */
class ResultPoller
{
    public function __construct(
        private readonly CompletionRouter $router,
        private readonly CompletionHandlers $handlers,
    ) {}

    /**
     * @return int Completions handled.
     */
    public function poll(): int
    {
        $cutoff = now()->subSeconds((int) config('ai.completion_poll_grace_seconds'));
        $limit = (int) config('ai.sweep_batch_size');
        $handled = 0;

        foreach (RunJobType::cases() as $type) {
            $ids = DB::table($type->runTable())
                ->whereNull('result_handled_at')
                ->whereNotIn('status', CompletionRouter::UNFINISHED_STATUSES)
                ->where(fn (Builder $query) => $query->whereNull('finished_at')->orWhere('finished_at', '<', $cutoff))
                ->orderBy('id')
                ->limit($limit)
                ->pluck('id');

            foreach ($ids as $id) {
                $handled += $this->count($this->router->route(CompletionMessage::forRun($type, (int) $id)));
            }
        }

        // Until P6-R2 registers its handler, nobody can notify a drift row, so they are left for it.
        if ($this->handlers->has(CompletionJobType::Part3Evaluation)) {
            $ids = DB::table('drift_measurements')
                ->where('is_drifted', true)
                ->whereNull('notified_at')
                ->orderBy('id')
                ->limit($limit)
                ->pluck('id');

            foreach ($ids as $id) {
                $handled += $this->count($this->router->route(CompletionMessage::forDrift((int) $id)));
            }
        }

        return $handled;
    }

    private function count(RoutingResult $result): int
    {
        return $result === RoutingResult::Handled ? 1 : 0;
    }
}
