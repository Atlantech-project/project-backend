<?php

namespace App\Modules\AiBridge\Messages;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\BaplieParseSource;

/**
 * C-04 · BAPLIE_PARSE on `queue:edi` (CT-12). `run_id` is `baplie_parse_runs.id`.
 */
final class BaplieParseMessage
{
    /**
     * The user is `uploaded_by` for FILE and the correcting user for STAGED_PAYLOAD.
     */
    public static function make(int $baplieParseRunId, int $baplieFileId, BaplieParseSource $source, int $triggeredByUserId): AiJob
    {
        return new AiJob(AiJobType::BaplieParse, $baplieParseRunId, $triggeredByUserId, [
            'baplie_file_id' => $baplieFileId,
            'source' => $source->value,
        ]);
    }
}
