<?php

namespace App\Modules\AiBridge\Publishing;

use App\Modules\AiBridge\Messages\AiJob;
use App\Modules\AiBridge\Testing\FakeAiJobPublisher;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Sends jobs to the AI workers: wraps an AiJob in the JSON envelope v1, validates the whole message
 * and RPUSHes it to the job type's queue on the unprefixed `ai` Redis connection (CT-08, DEC-04).
 * The caller commits the run row first and publishes after commit (P3-I2).
 */
class AiJobPublisher
{
    public const CONTRACT_VERSION = '1.0';

    public function __construct(private readonly EnvelopeValidator $validator) {}

    /**
     * Replaces the publisher in the container with one that records messages instead of pushing them.
     */
    public static function fake(): FakeAiJobPublisher
    {
        $fake = app(FakeAiJobPublisher::class);
        app()->instance(self::class, $fake);

        return $fake;
    }

    /**
     * @return PublishedAiJob The job_id and the message as it was pushed.
     *
     * @throws InvalidAiEnvelope
     */
    public function publish(AiJob $job): PublishedAiJob
    {
        $jobId = (string) Str::uuid();

        $message = json_encode([
            'contract_version' => self::CONTRACT_VERSION,
            'job_type' => $job->jobType->value,
            'job_id' => $jobId,
            'run_id' => $job->runId,
            'enqueued_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'triggered_by_user_id' => $job->triggeredByUserId,
            'payload' => $job->payload,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->validator->validate(json_decode($message, flags: JSON_THROW_ON_ERROR));

        $this->push($job->jobType->queue(), $message);

        return new PublishedAiJob($jobId, $message);
    }

    protected function push(string $queue, string $message): void
    {
        Redis::connection('ai')->rpush($queue, $message);
    }
}
