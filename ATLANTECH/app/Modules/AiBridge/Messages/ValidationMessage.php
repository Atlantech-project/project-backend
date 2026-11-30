<?php

namespace App\Modules\AiBridge\Messages;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\ValidationType;

/**
 * C-05 · VALIDATION on `queue:validate` (CT-13). No run row: `run_id` is null and `job_id` is the only key.
 */
final class ValidationMessage
{
    /**
     * @param  list<array<string, mixed>>  $changes  BERTH, PILOT, TUG and START_TIME items, validated together.
     */
    public static function override(int $recommendationOptionId, array $changes, int $officerUserId): AiJob
    {
        return self::make(ValidationType::Override, $recommendationOptionId, ['changes' => $changes], $officerUserId);
    }

    /**
     * @param  list<array{manifest_entry_id: int, yard_block_id: int, yard_slot_id: int|null}>  $placements
     */
    public static function yardAdjustment(int $terminalRecommendationId, array $placements, int $plannerUserId): AiJob
    {
        return self::make(ValidationType::YardAdjustment, $terminalRecommendationId, ['placements' => $placements], $plannerUserId);
    }

    /**
     * @param  array<string, mixed>  $proposedChange
     */
    private static function make(ValidationType $type, int $subjectId, array $proposedChange, int $userId): AiJob
    {
        return new AiJob(AiJobType::Validation, null, $userId, [
            'validation_type' => $type->value,
            'subject_id' => $subjectId,
            'proposed_change' => $proposedChange,
        ]);
    }
}
