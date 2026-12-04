<?php

namespace App\Modules\AiBridge\Publishing;

/**
 * What `AiJobPublisher::publish()` pushed.
 */
final readonly class PublishedAiJob
{
    /**
     * @param  string  $jobId  The correlation key of the C-06 completion message.
     * @param  string  $message  The exact bytes on the queue, as `LPOS` needs them to find the message again (P3-I2).
     */
    public function __construct(public string $jobId, public string $message) {}
}
