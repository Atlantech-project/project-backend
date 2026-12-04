<?php

use App\Modules\MasterData\Enums\ConstraintTypeUnit;
use App\Modules\MasterData\Enums\SafetyConstraintState;
use App\Modules\MasterData\Http\Requests\SafetyConstraintRules;
use Carbon\CarbonImmutable;

test('the state of a period is computed against now, with an exclusive end', function (string $from, ?string $to, SafetyConstraintState $expected) {
    $now = CarbonImmutable::parse('2026-12-10 12:00:00');

    expect(SafetyConstraintState::of(CarbonImmutable::parse($from), $to === null ? null : CarbonImmutable::parse($to), $now))
        ->toBe($expected);
})->with([
    'starts later' => ['2026-12-10 12:00:01', null, SafetyConstraintState::Upcoming],
    'starts now, open' => ['2026-12-10 12:00:00', null, SafetyConstraintState::Active],
    'ends later' => ['2026-12-01 00:00:00', '2026-12-10 12:00:01', SafetyConstraintState::Active],
    'ends now' => ['2026-12-01 00:00:00', '2026-12-10 12:00:00', SafetyConstraintState::Expired],
    'ended' => ['2026-12-01 00:00:00', '2026-12-05 00:00:00', SafetyConstraintState::Expired],
]);

test('a value outside its unit range has a message key', function (ConstraintTypeUnit $unit, float $value, ?string $expected) {
    expect(SafetyConstraintRules::unitRangeError($unit, $value))->toBe($expected);
})->with([
    'percent 100' => [ConstraintTypeUnit::Percent, 100.0, null],
    'percent above 100' => [ConstraintTypeUnit::Percent, 100.001, 'errors.safety_constraints.percent_range'],
    'degrees below 360' => [ConstraintTypeUnit::Degrees, 359.999, null],
    'degrees 360' => [ConstraintTypeUnit::Degrees, 360.0, 'errors.safety_constraints.degrees_range'],
    'knots large' => [ConstraintTypeUnit::Knots, 500.0, null],
]);
