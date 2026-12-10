<?php

namespace App\Modules\AiBridge\Completion;

use App\Modules\AiBridge\Enums\CompletionJobType;
use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Reads a raw C-06 message from queue:ai-results and checks it against `c06-completion.schema.json`, the file the
 * workers build their messages from (CT-14). Same validator setup as `EnvelopeValidator`.
 */
class CompletionValidator
{
    private const string SCHEMA_BASE_URI = 'https://atlantech.io/contracts/ai/';

    private Validator $validator;

    public function __construct()
    {
        $this->validator = new Validator;
        $this->validator->setMaxErrors(10);
        $this->validator->resolver()->registerPrefix(self::SCHEMA_BASE_URI, base_path('docs/reference/contracts/ai'));
    }

    /**
     * @throws InvalidCompletionMessage
     */
    public function parse(string $raw): CompletionMessage
    {
        try {
            $decoded = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidCompletionMessage::notJson($exception->getMessage());
        }

        if (! is_object($decoded)) {
            throw InvalidCompletionMessage::notJson('the top level is not an object');
        }

        $result = $this->validator->validate($decoded, self::SCHEMA_BASE_URI.'c06-completion.schema.json');

        if ($result->hasError()) {
            throw InvalidCompletionMessage::withErrors((new ErrorFormatter)->format($result->error()));
        }

        $body = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        return new CompletionMessage(
            CompletionJobType::from($body['job_type']),
            $body['run_id'],
            $body['job_id'],
            CompletionSource::Message,
            $body,
        );
    }
}
