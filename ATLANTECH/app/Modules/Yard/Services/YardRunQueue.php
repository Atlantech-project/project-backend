<?php

namespace App\Modules\Yard\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Messages\YardPlacementMessage;
use App\Modules\AiBridge\Services\AiRunDispatcher;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Yard\Enums\TerminalRecommendationDecision;
use App\Modules\Yard\Enums\TerminalRecommendationLifecycleStatus;
use App\Modules\Yard\Enums\TerminalRecommendationType;
use App\Modules\Yard\Models\TerminalRecommendation;
use App\Modules\Yard\Models\YardPlacementItem;
use App\Modules\Yard\Models\YardRun;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Queues a yard placement run, for the first request and for "Regenerate" (CT-11). Lock order as the worker takes it
 * (CT-17 §8): the `terminal_recommendations` row, then `yard_runs`, then `yard_placement_items`.
 * Every write is audited (FR-GL-02); the deleted placement items get one summary row. Whether the recommendation may
 * be regenerated is the caller's rule.
 */
class YardRunQueue
{
    public function __construct(private readonly AiRunDispatcher $dispatcher, private readonly AuditService $audit) {}

    /**
     * @param  ?User  $actor  Null for the automatic trigger; the user who pressed "Regenerate" otherwise.
     *
     * @throws LogicException Without an open transaction, or for a recommendation that is not YARD_PLACEMENT.
     */
    public function queue(TerminalRecommendation $recommendation, int $operationalPlanId, ?User $actor): YardRun
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A run row is created in the same transaction as the change that causes it.');
        }

        $locked = TerminalRecommendation::query()->lockForUpdate()->findOrFail($recommendation->id);

        if ($locked->rec_type !== TerminalRecommendationType::YardPlacement) {
            throw new LogicException('Only a YARD_PLACEMENT recommendation has yard runs.');
        }

        $older = YardRun::query()
            ->where('terminal_recommendation_id', $locked->id)
            ->whereIn('status', [RunStatus::Queued, RunStatus::Running])
            ->lockForUpdate()
            ->get();

        foreach ($older as $replaced) {
            $replaced->forceFill(['status' => RunStatus::Replaced])->save();
            $this->audit->recordUpdated($replaced, $actor?->id);
        }

        $deletedItems = YardPlacementItem::query()->where('terminal_recommendation_id', $locked->id)->delete();

        if ($deletedItems > 0) {
            $this->audit->record(AuditLogAction::Delete, 'yard_placement_items', null, $actor?->id,
                ['terminal_recommendation_id' => $locked->id, 'deleted_items' => $deletedItems],
                null,
            );
        }

        $locked->forceFill([
            'lifecycle_status' => TerminalRecommendationLifecycleStatus::YardRecRequested,
            'failure_reason' => null,
            'confidence' => null,
            'rationale_template_id' => null,
            'rationale_params' => null,
            'decision' => TerminalRecommendationDecision::Pending,
            'decided_by' => null,
            'decided_at' => null,
            'decision_note' => null,
        ])->save();
        $this->audit->recordUpdated($locked, $actor?->id);

        $run = new YardRun(['terminal_recommendation_id' => $locked->id, 'triggered_by' => $actor?->id, 'queued_at' => now()]);
        $run->forceFill(['status' => RunStatus::Queued])->save();
        $this->audit->recordCreated($run->refresh(), $actor?->id);

        $this->dispatcher->queue(YardPlacementMessage::make($run->id, $locked->id, $operationalPlanId, $actor?->id));

        return $run;
    }
}
