<?php

namespace App\Modules\AiBridge\Mock;

use RuntimeException;

/**
 * A writer found, after it wrote rows, that the job cannot be finished. The worker rolls back everything and then ends the
 * run as FAILED with this category (CT-10 "Replacing the previous version"). A writer that wrote nothing yet can call
 * `fail()` itself.
 */
class MockRunFailed extends RuntimeException
{
    private function __construct(public readonly string $errorCategory, string $message)
    {
        parent::__construct($message);
    }

    public static function versionNotReplaceable(int $berthingRequestId, int $recommendationId): self
    {
        return new self('PRECONDITION_FAILED', "Recommendation {$recommendationId} of request {$berthingRequestId} can no longer be replaced.");
    }
}
