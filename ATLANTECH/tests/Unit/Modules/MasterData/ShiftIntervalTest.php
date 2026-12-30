<?php

use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Services\ShiftInterval;
use Carbon\CarbonImmutable;

/*
 * P4-L1, P2-F3 R7: a shift in port-local time as UTC instants, also on the nights Cairo changes its clock (2027-04-30 at
 * 00:00 forward, 2027-10-29 at 00:00 back to 23:00).
 */

function shiftInUtc(string $date, string $from, string $to, string $timezone = 'Africa/Cairo'): array
{
    $interval = ShiftInterval::of($date, new PortShift(['start_time' => $from, 'end_time' => $to]), $timezone);

    return [$interval->start->format('Y-m-d H:i'), $interval->end->format('Y-m-d H:i')];
}

it('converts the local times of a shift to UTC', function (string $date, string $from, string $to, array $expected) {
    expect(shiftInUtc($date, $from, $to))->toBe($expected);
})->with([
    'day shift in winter' => ['2027-03-10', '08:00:00', '16:00:00', ['2027-03-10 06:00', '2027-03-10 14:00']],
    'day shift in summer' => ['2027-07-10', '08:00:00', '16:00:00', ['2027-07-10 05:00', '2027-07-10 13:00']],
    'night shift ends on the next day' => ['2027-03-10', '20:00:00', '08:00:00', ['2027-03-10 18:00', '2027-03-11 06:00']],
    'shift that ends at midnight' => ['2027-03-10', '16:00:00', '00:00:00', ['2027-03-10 14:00', '2027-03-10 22:00']],
    'end in the hour the clock skips: moved forward' => ['2027-04-29', '20:00:00', '00:30:00', ['2027-04-29 18:00', '2027-04-29 22:30']],
    'night shift that loses an hour' => ['2027-04-29', '20:00:00', '08:00:00', ['2027-04-29 18:00', '2027-04-30 05:00']],
    'night shift that gains an hour' => ['2027-10-28', '20:00:00', '08:00:00', ['2027-10-28 17:00', '2027-10-29 06:00']],
    'end in the hour that occurs twice: the first one' => ['2027-10-28', '15:00:00', '23:30:00', ['2027-10-28 12:00', '2027-10-28 20:30']],
]);

it('keeps consecutive shifts joined on both changeover nights', function (string $date, string $handover) {
    $evening = shiftInUtc($date, '15:00:00', $handover);
    $night = shiftInUtc($handover < '12:00:00' ? CarbonImmutable::parse($date)->addDay()->toDateString() : $date, $handover, '07:00:00');

    expect($night[0])->toBe($evening[1]);
})->with([
    'the skipped hour' => ['2027-04-29', '00:30:00'],
    'the repeated hour' => ['2027-10-28', '23:30:00'],
]);

it('works in a time zone west of UTC', function () {
    // New York repeats 01:00 to 02:00 on 2027-11-07.
    expect(shiftInUtc('2027-11-06', '22:00:00', '01:30:00', 'America/New_York'))->toBe(['2027-11-07 02:00', '2027-11-07 05:30']);
});

it('covers a job only when the whole job is inside the shift', function (string $start, string $end, bool $covered) {
    $shift = ShiftInterval::of('2027-03-10', new PortShift(['start_time' => '08:00:00', 'end_time' => '16:00:00']), 'Africa/Cairo');

    expect($shift->covers(CarbonImmutable::parse($start, 'UTC'), CarbonImmutable::parse($end, 'UTC')))->toBe($covered);
})->with([
    'the exact shift' => ['2027-03-10 06:00', '2027-03-10 14:00', true],
    'starts a minute early' => ['2027-03-10 05:59', '2027-03-10 08:00', false],
    'crosses the end' => ['2027-03-10 13:00', '2027-03-10 14:01', false],
]);
