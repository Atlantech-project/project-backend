<?php

use App\Modules\AiBridge\Enums\ChangedResourceType;
use App\Modules\AiBridge\Messages\Part2SolveMessage;
use App\Modules\AiBridge\Messages\Part2Trigger;

/*
 * P3-I1: C-02 (CT-10) sending rules the schema cannot express.
 */

it('lets the highest-precedence trigger keep a request that two triggers name', function () {
    $job = Part2SolveMessage::make(2302, [
        Part2Trigger::manual([1548, 1549], 41),
        Part2Trigger::replan(1548, 311),
    ]);

    expect($job->payload)->toBe([
        'trigger_type' => 'REPLAN',
        'triggers' => [
            ['trigger_type' => 'REPLAN', 'berthing_request_ids' => [1548], 'operational_plan_id' => 311],
            ['trigger_type' => 'MANUAL', 'berthing_request_ids' => [1549], 'requested_by_user_id' => 41],
        ],
    ]);
});

it('merges new requests into one entry and resource changes into one entry with every changed resource once', function () {
    $job = Part2SolveMessage::make(2302, [
        Part2Trigger::newRequest([1560]),
        Part2Trigger::resourceChange([1550], [['type' => ChangedResourceType::Tug, 'id' => 7]]),
        Part2Trigger::newRequest([1561, 1560]),
        Part2Trigger::resourceChange([1553], [['type' => ChangedResourceType::Berth, 'id' => 12], ['type' => ChangedResourceType::Tug, 'id' => 7]]),
    ]);

    expect($job->payload)->toBe([
        'trigger_type' => 'RESOURCE_CHANGE',
        'triggers' => [
            [
                'trigger_type' => 'RESOURCE_CHANGE',
                'berthing_request_ids' => [1550, 1553],
                'changed_resources' => [['type' => 'TUG', 'id' => 7], ['type' => 'BERTH', 'id' => 12]],
            ],
            ['trigger_type' => 'NEW_REQUEST', 'berthing_request_ids' => [1560, 1561]],
        ],
    ])->and($job->triggeredByUserId)->toBeNull();
});

it('keeps the changed resources of two resource changes that name the same request', function () {
    $job = Part2SolveMessage::make(2302, [
        Part2Trigger::resourceChange([1550], [['type' => ChangedResourceType::Tug, 'id' => 7]]),
        Part2Trigger::resourceChange([1550], [['type' => ChangedResourceType::Berth, 'id' => 12]]),
    ]);

    expect($job->payload)->toBe([
        'trigger_type' => 'RESOURCE_CHANGE',
        'triggers' => [[
            'trigger_type' => 'RESOURCE_CHANGE',
            'berthing_request_ids' => [1550],
            'changed_resources' => [['type' => 'TUG', 'id' => 7], ['type' => 'BERTH', 'id' => 12]],
        ]],
    ]);
});

it('sends no resource of a resource change whose requests all belong to a replan', function () {
    $job = Part2SolveMessage::make(2302, [
        Part2Trigger::resourceChange([1540], [['type' => ChangedResourceType::Tug, 'id' => 7]]),
        Part2Trigger::resourceChange([1550], [['type' => ChangedResourceType::Berth, 'id' => 12]]),
        Part2Trigger::replan(1540, 311),
    ]);

    expect($job->payload['triggers'])->toBe([
        ['trigger_type' => 'REPLAN', 'berthing_request_ids' => [1540], 'operational_plan_id' => 311],
        ['trigger_type' => 'RESOURCE_CHANGE', 'berthing_request_ids' => [1550], 'changed_resources' => [['type' => 'BERTH', 'id' => 12]]],
    ]);
});

it('sends the user of the last manual trigger received in the envelope', function () {
    $job = Part2SolveMessage::make(2302, [
        Part2Trigger::manual([1548], 41, 'first'),
        Part2Trigger::manual([1549], 42),
    ]);

    expect($job->triggeredByUserId)->toBe(42)
        ->and($job->payload['triggers'])->toBe([
            ['trigger_type' => 'MANUAL', 'berthing_request_ids' => [1548], 'requested_by_user_id' => 41, 'context_note' => 'first'],
            ['trigger_type' => 'MANUAL', 'berthing_request_ids' => [1549], 'requested_by_user_id' => 42],
        ]);
});

it('sends no user when a replan took every request of the manual trigger', function () {
    $job = Part2SolveMessage::make(2302, [
        Part2Trigger::manual([1548], 41),
        Part2Trigger::replan(1548, 311),
    ]);

    expect($job->triggeredByUserId)->toBeNull()
        ->and($job->payload['triggers'])->toHaveCount(1);
});

it('refuses a solve with no trigger', function () {
    Part2SolveMessage::make(2302, []);
})->throws(InvalidArgumentException::class);
