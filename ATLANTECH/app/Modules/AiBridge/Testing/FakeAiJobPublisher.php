<?php

namespace App\Modules\AiBridge\Testing;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use PHPUnit\Framework\Assert;

/**
 * Test double from AiJobPublisher::fake(): builds and validates every message like the real publisher, then records it instead of pushing it.
 */
class FakeAiJobPublisher extends AiJobPublisher
{
    /**
     * @var array<string, list<array<string, mixed>>> Decoded messages keyed by queue.
     */
    private array $published = [];

    /**
     * @return list<array<string, mixed>>
     */
    public function published(AiJobType $jobType): array
    {
        return $this->published[$jobType->queue()] ?? [];
    }

    /**
     * @param  (callable(array<string, mixed>): bool)|null  $matches  Receives the decoded message.
     */
    public function assertPublished(AiJobType $jobType, ?callable $matches = null): void
    {
        $messages = array_filter($this->published($jobType), $matches ?? fn (): bool => true);

        Assert::assertNotEmpty($messages, "No matching {$jobType->value} message was published.");
    }

    public function assertNothingPublished(): void
    {
        Assert::assertSame([], $this->published, 'Unexpected AI messages were published.');
    }

    protected function push(string $queue, string $message): void
    {
        $this->published[$queue][] = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
    }
}
