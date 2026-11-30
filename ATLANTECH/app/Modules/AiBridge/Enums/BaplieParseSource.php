<?php

namespace App\Modules\AiBridge\Enums;

/**
 * `payload.source` of a BAPLIE_PARSE job (CT-12).
 * Inside the AI job message (JSON in Redis), not a column, so not in the status vocabulary (CT-21).
 *
 * @not-stored
 */
enum BaplieParseSource: string
{
    case File = 'FILE';
    case StagedPayload = 'STAGED_PAYLOAD';
}
