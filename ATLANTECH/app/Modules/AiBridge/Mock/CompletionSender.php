<?php

namespace App\Modules\AiBridge\Mock;

use App\Modules\AiBridge\Publishing\EnvelopeValidator;
use App\Modules\AiBridge\Publishing\InvalidAiEnvelope;
use App\Modules\AiBridge\Testing\FakeCompletionSender;
use Illuminate\Support\Facades\Redis;

/**
 * Sends the C-06 completion message of a mock worker with RPUSH on `queue:ai-results`, on the unprefixed `ai` Redis
 * connection (CT-14, CT-08). Only after the result transaction has committed (CT-08 §6 step 7).
 */
class CompletionSender
{
    public const QUEUE = 'queue:ai-results';

    public const WORKER_VERSION = 'mock-1.0';

    public function __construct(private readonly EnvelopeValidator $validator) {}

    /**
     * Replaces the sender in the container with one that records messages instead of pushing them.
     */
    public static function fake(): FakeCompletionSender
    {
        $fake = app(FakeCompletionSender::class);
        app()->instance(self::class, $fake);

        return $fake;
    }

    /**
     * @return array<string, mixed> The message as it was pushed.
     *
     * @throws InvalidAiEnvelope A mock bug: the message does not match the C-06 schema, so nothing is pushed.
     */
    public function send(MockJob $job, MockOutcome $outcome): array
    {
        $message = [
            'contract_version' => '1.0',
            'job_type' => $job->type->value,
            'job_id' => $job->jobId,
            'run_id' => $job->runId,
            'status' => $outcome->status,
            'outcome' => $outcome->outcome,
            'error_category' => $outcome->errorCategory,
            'finished_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'worker_version' => self::WORKER_VERSION,
            ...$outcome->completion,
        ];

        $json = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->validator->validateCompletion(json_decode($json, flags: JSON_THROW_ON_ERROR));
        $this->push($json);

        return $message;
    }

    protected function push(string $message): void
    {
        Redis::connection('ai')->rpush(self::QUEUE, $message);
    }
}
