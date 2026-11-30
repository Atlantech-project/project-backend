<?php

namespace App\Modules\AiBridge\Publishing;

use RuntimeException;

/**
 * A message that fails `envelope.schema.json`. It is a Backend bug and the message is never pushed (CT-08 §5 rule 2).
 */
class InvalidAiEnvelope extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  Schema errors keyed by JSON pointer.
     */
    public static function withErrors(string $jobType, array $errors): self
    {
        return new self("The {$jobType} message fails envelope.schema.json: ".json_encode($errors, JSON_UNESCAPED_SLASHES));
    }
}
