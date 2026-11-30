<?php

namespace App\Modules\AiBridge\Enums;

/**
 * `changed_resources[].type` of a RESOURCE_CHANGE entry (CT-10).
 * Inside the AI job message (JSON in Redis), not a column, so not in the status vocabulary (CT-21).
 *
 * @not-stored
 */
enum ChangedResourceType: string
{
    case Berth = 'BERTH';
    case Tug = 'TUG';
    case Pilot = 'PILOT';
}
