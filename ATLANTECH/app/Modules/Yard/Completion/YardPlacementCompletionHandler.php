<?php

namespace App\Modules\Yard\Completion;

use App\Modules\AiBridge\Completion\CompletionHandler;
use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\RunOutcome;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Yard\Enums\TerminalRecommendationLifecycleStatus;
use App\Modules\Yard\Models\TerminalRecommendation;
use App\Modules\Yard\Models\YardRun;

/**
 * YARD_PLACEMENT completions. For now only the failure the worker could not write: a run failed by the Backend's stale sweep
 * leaves its recommendation `YARD_REC_REQUESTED`, so it is moved to `GENERATION_FAILED` here and staff get "Regenerate"
 * (CT-11, P3-I3 Q10). P6-P2 adds the result part and `YARD_RECOMMENDATION_READY` / `_FAILED`.
 */
class YardPlacementCompletionHandler implements CompletionHandler
{
    public function __construct(private readonly AuditService $audit) {}

    public function handle(CompletionMessage $completion, ?RunOutcome $outcome): void
    {
        if ($outcome === null || ! $outcome->failed()) {
            return;
        }

        $run = YardRun::query()->findOrFail($completion->runId);
        $recommendation = TerminalRecommendation::query()->lockForUpdate()->find($run->terminal_recommendation_id);

        // A worker that failed wrote GENERATION_FAILED itself; a newer run (Regenerate) owns the row now.
        if ($recommendation === null
            || $recommendation->lifecycle_status !== TerminalRecommendationLifecycleStatus::YardRecRequested
            || $this->hasNewerRun($run)) {
            return;
        }

        $recommendation->forceFill([
            'lifecycle_status' => TerminalRecommendationLifecycleStatus::GenerationFailed,
            'failure_reason' => mb_substr("{$outcome->errorCategory}: The yard run did not finish; the Backend marked it as failed.", 0, 500),
        ])->save();
        $this->audit->recordUpdated($recommendation, null);
    }

    private function hasNewerRun(YardRun $run): bool
    {
        return YardRun::query()
            ->where('terminal_recommendation_id', $run->terminal_recommendation_id)
            ->where('id', '>', $run->id)
            ->exists();
    }
}
