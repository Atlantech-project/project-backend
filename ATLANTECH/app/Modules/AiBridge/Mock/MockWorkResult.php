<?php

namespace App\Modules\AiBridge\Mock;

/**
 * What `MockWorker::process()` did with one message. Not stored.
 *
 * @not-stored
 */
enum MockWorkResult: string
{
    /** The result was written and a C-06 was sent. */
    case Sent = 'sent';

    /** The scenario sends nothing on purpose (`NO_RESPONSE`, CT-19 §3). */
    case NoResponse = 'no_response';

    /** The run was not QUEUED: a duplicate or replaced delivery (CT-08 §6 step 4). */
    case Ignored = 'ignored';

    /** The run was no longer RUNNING at the final update: everything was rolled back (CT-08 §6 step 6). */
    case Abandoned = 'abandoned';

    /** The message could not be read well enough to answer it (CT-08 §6 step 3). */
    case Dropped = 'dropped';
}
