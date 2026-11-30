<?php

namespace App\Modules\AiBridge\Messages;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\Part1RunReason;

/**
 * C-01 · PART1_RUN on `queue:part1` (CT-09). `run_id` is `part1_runs.id`.
 */
final class Part1RunMessage
{
    /**
     * The user is dropped for CUSTOMS_APPROVAL, which is an automatic trigger (CT-08 §3).
     * `manual_forecast_run_id` goes with MANUAL_DATA only; the schema refuses it with any other reason.
     */
    public static function make(
        int $part1RunId,
        int $berthingRequestId,
        Part1RunReason $reason,
        ?int $triggeredByUserId,
        ?int $manualForecastRunId = null,
    ): AiJob {
        $payload = [
            'berthing_request_id' => $berthingRequestId,
            'reason' => $reason->value,
        ];

        if ($manualForecastRunId !== null) {
            $payload['manual_forecast_run_id'] = $manualForecastRunId;
        }

        return new AiJob(
            AiJobType::Part1Run,
            $part1RunId,
            $reason === Part1RunReason::CustomsApproval ? null : $triggeredByUserId,
            $payload,
        );
    }
}
