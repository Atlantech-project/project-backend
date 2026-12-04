<?php

namespace App\Modules\MasterData\Services;

use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;

/**
 * Reads the berthing request settings from `port_settings` (P3-G1, CT-18), on every call so a change applies to the next
 * request. As `PortSettingMinAppVersion`: a missing row means the port is not provisioned (503), and so does a value that
 * is not a whole number inside the row's `min_value` and `max_value`.
 */
class PortSettingBerthingRules
{
    public const string SAME_CALL_WINDOW_KEY = 'berthing_same_call_window_hours';

    public const string ETA_PAST_TOLERANCE_KEY = 'berthing_eta_past_tolerance_hours';

    /**
     * Two requests of one vessel whose arrivals are this many hours apart, or fewer, are the same call.
     */
    public function sameCallWindowHours(): int
    {
        return $this->wholeNumber(self::SAME_CALL_WINDOW_KEY);
    }

    /**
     * How many hours in the past `requested_eta` may be.
     */
    public function etaPastToleranceHours(): int
    {
        return $this->wholeNumber(self::ETA_PAST_TOLERANCE_KEY);
    }

    /**
     * @throws ApiProblemException 503 SERVICE_UNAVAILABLE.
     */
    private function wholeNumber(string $key): int
    {
        $setting = PortSetting::query()->where('setting_key', $key)->first();

        if ($setting === null || ! ctype_digit($setting->setting_value)) {
            throw new ApiProblemException(ErrorCode::ServiceUnavailable);
        }

        $value = (int) $setting->setting_value;

        if (($setting->min_value !== null && $value < (float) $setting->min_value) || ($setting->max_value !== null && $value > (float) $setting->max_value)) {
            throw new ApiProblemException(ErrorCode::ServiceUnavailable);
        }

        return $value;
    }
}
