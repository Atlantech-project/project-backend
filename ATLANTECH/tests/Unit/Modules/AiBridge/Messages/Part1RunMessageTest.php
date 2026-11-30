<?php

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\AiBridge\Messages\Part1RunMessage;

/*
 * P3-I1: C-01 (CT-09). The schema checks the payload shape; this is the rule it cannot see.
 */

it('sends no user for a customs approval because it is an automatic trigger', function () {
    $job = Part1RunMessage::make(812, 1550, Part1RunReason::CustomsApproval, 41);

    expect($job->jobType)->toBe(AiJobType::Part1Run)
        ->and($job->runId)->toBe(812)
        ->and($job->triggeredByUserId)->toBeNull()
        ->and($job->payload)->toBe(['berthing_request_id' => 1550, 'reason' => 'CUSTOMS_APPROVAL']);
});

it('keeps the acting user and the forecast run for manual data', function () {
    $job = Part1RunMessage::make(813, 1550, Part1RunReason::ManualData, 41, 77);

    expect($job->triggeredByUserId)->toBe(41)
        ->and($job->payload)->toBe(['berthing_request_id' => 1550, 'reason' => 'MANUAL_DATA', 'manual_forecast_run_id' => 77]);
});
