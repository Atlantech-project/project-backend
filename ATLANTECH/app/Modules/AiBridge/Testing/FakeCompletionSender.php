<?php

namespace App\Modules\AiBridge\Testing;

use App\Modules\AiBridge\Mock\CompletionSender;
use PHPUnit\Framework\Assert;

/**
 * Test double from CompletionSender::fake(): builds and validates every C-06 like the real sender, then records it.
 */
class FakeCompletionSender extends CompletionSender
{
    /**
     * @var list<array<string, mixed>>
     */
    private array $sent = [];

    /**
     * @return list<array<string, mixed>>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->sent, 'Unexpected C-06 messages were sent.');
    }

    protected function push(string $message): void
    {
        $this->sent[] = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
    }
}
