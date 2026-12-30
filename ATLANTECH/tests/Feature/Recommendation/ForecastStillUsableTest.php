<?php

use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Environment\Enums\ForecastRunPullType;
use App\Modules\Environment\Enums\ForecastRunStatus;
use App\Modules\Environment\Models\ForecastRun;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Services\ForecastStillUsable;
use App\Modules\Shared\Errors\ApiProblemException;
use Illuminate\Support\Facades\DB;

/*
 * P4-J3: the forecast re-check of a window confirmation (FR-EW-10, DEC-03, FR-ENV-05). Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    $this->freezeSecond();
    PortSetting::factory()->create(['setting_key' => ForecastStillUsable::MAX_AGE_SETTING_KEY, 'setting_value' => '48']);
    $this->request = BerthingRequest::factory()->create();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A SUCCESS on-demand run of the request, pulled an hour ago and covering five days.
 *
 * @param  array<string, mixed>  $attributes
 */
function confirmationForecast(BerthingRequest $request, array $attributes = []): ForecastRun
{
    return ForecastRun::factory()->create($attributes + [
        'pull_type' => ForecastRunPullType::OnDemand,
        'berthing_request_id' => $request->id,
        'pulled_at' => now()->subHour(),
        'horizon_start' => now()->subHour(),
        'horizon_end' => now()->addDays(5),
    ]);
}

/**
 * Whether the window of a proposal computed from `$forecast` can still be confirmed.
 */
function windowStillUsable(BerthingRequest $request, ForecastRun $forecast, int $startsInHours = 24): bool
{
    $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id, 'forecast_run_id' => $forecast->id]);
    $window = FeasibleWindow::factory()->create([
        'proposal_id' => $proposal->id,
        'window_start' => now()->addHours($startsInHours),
        'window_end' => now()->addHours($startsInHours + 4),
    ]);

    return app(ForecastStillUsable::class)->for($proposal->refresh(), $window->refresh());
}

it('accepts the newest usable forecast of the request', function () {
    expect(windowStillUsable($this->request, confirmationForecast($this->request)))->toBeTrue();
});

it('refuses when a newer usable run arrived', function (bool $scheduled) {
    $used = confirmationForecast($this->request);
    confirmationForecast($this->request, ['pulled_at' => now()] + ($scheduled
        ? ['pull_type' => ForecastRunPullType::Scheduled, 'berthing_request_id' => null]
        : []));

    expect(windowStillUsable($this->request, $used))->toBeFalse();
})->with(['scheduled pull' => true, 'run of the same request' => false]);

it('ignores a newer run that is not usable', function (Closure $attributes) {
    $used = confirmationForecast($this->request);
    confirmationForecast($this->request, $attributes() + ['pulled_at' => now()]);

    expect(windowStillUsable($this->request, $used))->toBeTrue();
})->with([
    'failed' => [fn () => ['status' => ForecastRunStatus::Failed]],
    'of another request' => [fn () => ['berthing_request_id' => BerthingRequest::factory()->create()->id]],
    'horizon ends before the window' => [fn () => ['horizon_end' => now()->addHours(2)]],
]);

it('refuses a forecast older than the allowed age', function () {
    $old = confirmationForecast($this->request, ['pulled_at' => now()->subHours(49), 'horizon_start' => now()->subHours(49)]);

    expect(windowStillUsable($this->request, $old))->toBeFalse();
});

it('accepts a forecast exactly at the allowed age', function () {
    $edge = confirmationForecast($this->request, ['pulled_at' => now()->subHours(48), 'horizon_start' => now()->subHours(48)]);

    expect(windowStillUsable($this->request, $edge))->toBeTrue();
});

it('counts a newer pull that covers the rest of an open window', function () {
    $used = confirmationForecast($this->request, ['pulled_at' => now()->subHours(3), 'horizon_start' => now()->subHours(3)]);
    confirmationForecast($this->request, ['pulled_at' => now(), 'horizon_start' => now()]);

    expect(windowStillUsable($this->request, $used, startsInHours: -1))->toBeFalse();
});

it('answers 503 without the age setting', function () {
    PortSetting::query()->where('setting_key', ForecastStillUsable::MAX_AGE_SETTING_KEY)->delete();

    windowStillUsable($this->request, confirmationForecast($this->request));
})->throws(ApiProblemException::class);
