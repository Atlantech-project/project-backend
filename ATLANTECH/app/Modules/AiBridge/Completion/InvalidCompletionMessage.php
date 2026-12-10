<?php

namespace App\Modules\AiBridge\Completion;

use RuntimeException;

/**
 * A message on queue:ai-results that is not JSON or fails `c06-completion.schema.json`. The consumer logs it and drops it.
 */
class InvalidCompletionMessage extends RuntimeException
{
    public static function notJson(string $reason): self
    {
        return new self("The completion message is not a JSON object: {$reason}");
    }

    /**
     * @param  array<string, list<string>>  $errors  Schema errors keyed by JSON pointer.
     */
    public static function withErrors(array $errors): self
    {
        return new self('The completion message fails c06-completion.schema.json: '.json_encode($errors, JSON_UNESCAPED_SLASHES));
    }
}
