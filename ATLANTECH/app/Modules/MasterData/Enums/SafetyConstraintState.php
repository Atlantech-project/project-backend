<?php

namespace App\Modules\MasterData\Enums;

use Carbon\CarbonInterface;

/**
 * Where a safety constraint's period stands against now (P2-F5, P-59 filter "active / upcoming / expired"). Computed
 * from `active_from` and `active_to`, never stored, so not in the status vocabulary (CT-21).
 *
 * @not-stored
 */
enum SafetyConstraintState: string
{
    case Active = 'ACTIVE';
    case Upcoming = 'UPCOMING';
    case Expired = 'EXPIRED';

    /**
     * The state of the period `[from, to)` at `now`; a null `to` never ends.
     */
    public static function of(CarbonInterface $from, ?CarbonInterface $to, CarbonInterface $now): self
    {
        if ($from->gt($now)) {
            return self::Upcoming;
        }

        if ($to !== null && $to->lte($now)) {
            return self::Expired;
        }

        return self::Active;
    }
}
