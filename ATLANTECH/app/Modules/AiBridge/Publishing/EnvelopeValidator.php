<?php

namespace App\Modules\AiBridge\Publishing;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Checks a whole message (envelope + payload) against the contract v1 JSON Schemas in docs/reference/contracts/ai,
 * the same files the AI workers validate with (CT-08 §5 rule 2, §6 step 2).
 */
class EnvelopeValidator
{
    private const SCHEMA_BASE_URI = 'https://atlantech.io/contracts/ai/';

    private Validator $validator;

    public function __construct()
    {
        $this->validator = new Validator;
        $this->validator->setMaxErrors(10);
        $this->validator->resolver()->registerPrefix(self::SCHEMA_BASE_URI, base_path('docs/reference/contracts/ai'));
    }

    /**
     * @param  object  $message  The decoded JSON exactly as it will be pushed.
     *
     * @throws InvalidAiEnvelope
     */
    public function validate(object $message): void
    {
        $this->check($message, 'envelope.schema.json');
    }

    /**
     * Checks a C-06 completion message (CT-14) the same way. Used by the mock workers (P3-I6) before they push it.
     *
     * @param  object  $message  The decoded JSON exactly as it will be pushed.
     *
     * @throws InvalidAiEnvelope
     */
    public function validateCompletion(object $message): void
    {
        $this->check($message, 'c06-completion.schema.json');
    }

    private function check(object $message, string $schema): void
    {
        $result = $this->validator->validate($message, self::SCHEMA_BASE_URI.$schema);

        if ($result->hasError()) {
            throw InvalidAiEnvelope::withErrors((string) ($message->job_type ?? 'unknown'), (new ErrorFormatter)->format($result->error()));
        }
    }
}
