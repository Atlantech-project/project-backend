<?php

namespace App\Modules\AiBridge\Messages;

use App\Modules\AiBridge\Enums\AiJobType;

/**
 * C-03 · YARD_PLACEMENT on `queue:yard` (CT-11). `run_id` is `yard_runs.id`.
 */
final class YardPlacementMessage
{
    /**
     * The user is null for the automatic trigger and the user who pressed "Regenerate" otherwise.
     */
    public static function make(int $yardRunId, int $terminalRecommendationId, int $operationalPlanId, ?int $triggeredByUserId): AiJob
    {
        return new AiJob(AiJobType::YardPlacement, $yardRunId, $triggeredByUserId, [
            'terminal_recommendation_id' => $terminalRecommendationId,
            'operational_plan_id' => $operationalPlanId,
        ]);
    }
}
