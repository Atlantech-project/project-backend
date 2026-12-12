<?php

namespace App\Modules\AiBridge\Completion;

/**
 * Where a completion came from: its C-06 message on queue:ai-results, or the poller that found the finished run without
 * one (CT-14). Written into the claim's audit row, so a POLLER share above zero shows lost messages.
 *
 * @not-stored
 */
enum CompletionSource: string
{
    case Message = 'MESSAGE';
    case Poller = 'POLLER';
}
