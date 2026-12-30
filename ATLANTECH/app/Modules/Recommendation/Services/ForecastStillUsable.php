<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\Environment\Enums\ForecastRunStatus;
use App\Modules\Environment\Models\ForecastRun;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;

/**
 * The window re-check at confirmation (FR-EW-10, DEC-03, AIBD-034): the forecast the proposal was computed from is still
 * the newest usable one of its request. No safety limit is checked again here; that is a recompute.
 *
 * Usable: a SUCCESS run, scheduled or of this request, pulled within `part1_stored_data_max_age_hours`, whose horizon
 * covers what is left of the window (FR-ENV-05).
 */
class ForecastStillUsable
{
    public const string MAX_AGE_SETTING_KEY = 'part1_stored_data_max_age_hours';

    /**
     * @throws ApiProblemException 503 SERVICE_UNAVAILABLE when the age setting is missing or not a whole number.
     */
    public function for(EntryWindowProposal $proposal, FeasibleWindow $window): bool
    {
        $newestId = ForecastRun::query()
            ->where('status', ForecastRunStatus::Success)
            ->where(fn ($query) => $query
                ->whereNull('berthing_request_id')
                ->orWhere('berthing_request_id', $proposal->berthing_request_id))
            ->where('pulled_at', '>=', now()->subHours($this->maxAgeHours()))
            ->where('horizon_start', '<=', $window->window_start->max(now()))
            ->where('horizon_end', '>=', $window->window_end)
            ->orderByDesc('pulled_at')
            ->orderByDesc('id')
            ->value('id');

        return $newestId !== null && (int) $newestId === (int) $proposal->forecast_run_id;
    }

    /**
     * @throws ApiProblemException
     */
    private function maxAgeHours(): int
    {
        $value = PortSetting::query()->where('setting_key', self::MAX_AGE_SETTING_KEY)->value('setting_value');

        if ($value === null || ! ctype_digit($value)) {
            throw new ApiProblemException(ErrorCode::ServiceUnavailable);
        }

        return (int) $value;
    }
}
