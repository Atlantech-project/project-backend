<?php

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\BaplieParseSource;
use App\Modules\AiBridge\Enums\ChangedResourceType;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\AiBridge\Messages\AiJob;
use App\Modules\AiBridge\Messages\BaplieParseMessage;
use App\Modules\AiBridge\Messages\Part1RunMessage;
use App\Modules\AiBridge\Messages\Part2SolveMessage;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Messages\ValidationMessage;
use App\Modules\AiBridge\Messages\YardPlacementMessage;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Publishing\InvalidAiEnvelope;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
 * P3-I1: the publisher pushes JSON envelope v1 messages (CT-08) to real Redis, on the database phpunit.xml sets for the AI queues.
 */

beforeEach(function () {
    expect(config('database.redis.ai.database'))->toBe('15');

    Redis::connection('ai')->del(array_map(fn (AiJobType $type): string => $type->queue(), AiJobType::cases()));
});

/**
 * @return list<array<string, mixed>>
 */
function queuedMessages(AiJobType $jobType): array
{
    return array_map(
        fn (string $message): array => json_decode($message, true, flags: JSON_THROW_ON_ERROR),
        Redis::connection('ai')->lrange($jobType->queue(), 0, -1),
    );
}

dataset('one job of each type', [
    'C-01 customs approval' => [fn (): AiJob => Part1RunMessage::make(812, 1550, Part1RunReason::CustomsApproval, 41), 'queue:part1', 812, null],
    'C-01 manual data' => [fn (): AiJob => Part1RunMessage::make(813, 1550, Part1RunReason::ManualData, 41, 77), 'queue:part1', 813, 41],
    'C-02' => [fn (): AiJob => Part2SolveMessage::make(2302, [
        Part2Trigger::newRequest([1560, 1561]),
        Part2Trigger::resourceChange([1550], [['type' => ChangedResourceType::Tug, 'id' => 7]]),
        Part2Trigger::manual([1548], 41, 'Agent asked to regenerate'),
        Part2Trigger::replan(1540, 311),
    ]), 'queue:part2', 2302, 41],
    'C-03' => [fn (): AiJob => YardPlacementMessage::make(97, 640, 311, null), 'queue:yard', 97, null],
    'C-04' => [fn (): AiJob => BaplieParseMessage::make(318, 205, BaplieParseSource::File, 41), 'queue:edi', 318, 41],
    'C-05 override' => [fn (): AiJob => ValidationMessage::override(9031, [
        ['component_type' => 'BERTH', 'override_berth_id' => 14],
        ['component_type' => 'TUG', 'original_tugboat_id' => null, 'override_tugboat_id' => 5],
    ], 41), 'queue:validate', null, 41],
    'C-05 yard adjustment' => [fn (): AiJob => ValidationMessage::yardAdjustment(640, [
        ['manifest_entry_id' => 99812, 'yard_block_id' => 31, 'yard_slot_id' => null],
    ], 41), 'queue:validate', null, 41],
]);

it('pushes each job type to its own queue as one JSON envelope v1', function (Closure $makeJob, string $queue, ?int $runId, ?int $userId) {
    $this->freezeTime();
    $job = $makeJob();

    $published = app(AiJobPublisher::class)->publish($job);

    $messages = queuedMessages($job->jobType);
    expect($job->jobType->queue())->toBe($queue)
        ->and($messages)->toHaveCount(1)
        ->and(array_keys($messages[0]))->toBe(['contract_version', 'job_type', 'job_id', 'run_id', 'enqueued_at', 'triggered_by_user_id', 'payload'])
        ->and($messages[0])->toMatchArray([
            'contract_version' => '1.0',
            'job_type' => $job->jobType->value,
            'job_id' => $published->jobId,
            'run_id' => $runId,
            'enqueued_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'triggered_by_user_id' => $userId,
            'payload' => $job->payload,
        ])
        ->and(Str::isUuid($published->jobId))->toBeTrue()
        ->and(Redis::connection('ai')->lrange($queue, 0, -1))->toBe([$published->message]);
})->with('one job of each type');

it('writes the bare queue key that a worker without the Laravel prefix reads', function () {
    app(AiJobPublisher::class)->publish(BaplieParseMessage::make(318, 205, BaplieParseSource::File, 41));

    $worker = new \Redis;
    $worker->connect(config('database.redis.ai.host'), (int) config('database.redis.ai.port'));
    $worker->select(15);

    expect($worker->lLen('queue:edi'))->toBe(1)
        ->and(json_decode($worker->lPop('queue:edi'), true)['run_id'])->toBe(318);
});

it('keeps messages in the order they were published so a BLPOP worker reads them first in first out', function () {
    $publisher = app(AiJobPublisher::class);
    $firstJobId = $publisher->publish(BaplieParseMessage::make(318, 205, BaplieParseSource::File, 41))->jobId;
    $secondJobId = $publisher->publish(BaplieParseMessage::make(319, 206, BaplieParseSource::StagedPayload, 42))->jobId;

    expect(array_column(queuedMessages(AiJobType::BaplieParse), 'job_id'))->toBe([$firstJobId, $secondJobId])
        ->and($firstJobId)->not->toBe($secondJobId);
});

it('throws and pushes nothing when the message fails the contract schema', function (Closure $makeJob) {
    $job = $makeJob();

    expect(fn () => app(AiJobPublisher::class)->publish($job))->toThrow(InvalidAiEnvelope::class)
        ->and(Redis::connection('ai')->llen($job->jobType->queue()))->toBe(0);
})->with([
    'MANUAL_DATA without its forecast run' => [fn (): AiJob => Part1RunMessage::make(812, 1550, Part1RunReason::ManualData, 41)],
    'a forecast run with another reason' => [fn (): AiJob => Part1RunMessage::make(812, 1550, Part1RunReason::Recompute, 41, 77)],
    'a run id on VALIDATION' => [fn (): AiJob => new AiJob(AiJobType::Validation, 5, 41, ['validation_type' => 'OVERRIDE', 'subject_id' => 9031, 'proposed_change' => ['changes' => [['component_type' => 'BERTH', 'override_berth_id' => 14]]]])],
    'no user on VALIDATION' => [fn (): AiJob => new AiJob(AiJobType::Validation, null, null, ['validation_type' => 'OVERRIDE', 'subject_id' => 9031, 'proposed_change' => ['changes' => [['component_type' => 'BERTH', 'override_berth_id' => 14]]]])],
    'no run id on a run job' => [fn (): AiJob => new AiJob(AiJobType::YardPlacement, null, null, ['terminal_recommendation_id' => 640, 'operational_plan_id' => 311])],
    'an extra payload field' => [fn (): AiJob => new AiJob(AiJobType::BaplieParse, 318, 41, ['baplie_file_id' => 205, 'source' => 'FILE', 'priority' => 1])],
    'a value outside the enum' => [fn (): AiJob => new AiJob(AiJobType::BaplieParse, 318, 41, ['baplie_file_id' => 205, 'source' => 'UPLOAD'])],
    'a tug change with neither tug' => [fn (): AiJob => ValidationMessage::override(9031, [['component_type' => 'TUG', 'original_tugboat_id' => null, 'override_tugboat_id' => null]], 41)],
]);

describe('fake', function () {
    it('records the message instead of pushing it to Redis', function () {
        $fake = AiJobPublisher::fake();

        app(AiJobPublisher::class)->publish(YardPlacementMessage::make(97, 640, 311, null));

        $fake->assertPublished(AiJobType::YardPlacement, fn (array $message): bool => $message['payload']['terminal_recommendation_id'] === 640);
        expect(Redis::connection('ai')->llen('queue:yard'))->toBe(0);
    });

    it('still refuses a message that fails the contract schema', function () {
        $fake = AiJobPublisher::fake();

        expect(fn () => app(AiJobPublisher::class)->publish(Part1RunMessage::make(812, 1550, Part1RunReason::ManualData, 41)))
            ->toThrow(InvalidAiEnvelope::class);
        $fake->assertNothingPublished();
    });
});
