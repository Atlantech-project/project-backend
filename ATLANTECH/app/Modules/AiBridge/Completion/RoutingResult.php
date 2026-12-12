<?php

namespace App\Modules\AiBridge\Completion;

/**
 * What `CompletionRouter::route()` did with one completion.
 *
 * @not-stored
 */
enum RoutingResult
{
    /** Claimed and handled. */
    case Handled;

    /** A duplicate, or a run that is not finished, unknown or already handled: nothing to do. */
    case Skipped;

    /** The handler threw; everything rolled back and the poller tries again. */
    case Failed;
}
