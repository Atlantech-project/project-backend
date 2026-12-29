<?php

namespace App\Modules\MasterData\Services;

use App\Modules\MasterData\Models\PortShift;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;

/**
 * One worked shift as real UTC instants (P4-L1, P2-F3 R7 and Q12). Schedules hold a port-local date and port-local times,
 * while jobs are in UTC, so a shift is an hour longer or shorter on the night the clock changes.
 *
 * A local time that the change skips moves forward, and a time that occurs twice means its first occurrence. Both ends use
 * the same rule, so two consecutive shifts stay joined.
 */
final readonly class ShiftInterval
{
    private function __construct(public CarbonImmutable $start, public CarbonImmutable $end) {}

    /**
     * @param  string  $shiftDate  Port-local date the shift starts on, `Y-m-d`.
     * @param  string  $timezone  `port_profiles.timezone`.
     */
    public static function of(string $shiftDate, PortShift $shift, string $timezone): self
    {
        $endsNextDay = $shift->end_time <= $shift->start_time;
        $endDate = $endsNextDay ? CarbonImmutable::parse($shiftDate, 'UTC')->addDay()->toDateString() : $shiftDate;

        return new self(
            self::toUtc("{$shiftDate} {$shift->start_time}", $timezone),
            self::toUtc("{$endDate} {$shift->end_time}", $timezone),
        );
    }

    /**
     * Whether the whole job fits in the shift (DEC-32 rule 1b). A job may start and end with the shift.
     */
    public function covers(CarbonInterface $start, CarbonInterface $end): bool
    {
        return $this->start->lessThanOrEqualTo($start) && $this->end->greaterThanOrEqualTo($end);
    }

    /**
     * PHP does not promise which of two equal local times it picks, so the UTC offsets around the time are tried here.
     */
    private static function toUtc(string $localTime, string $timezone): CarbonImmutable
    {
        $zone = new DateTimeZone($timezone);
        $wallClock = CarbonImmutable::parse($localTime, 'UTC');
        $offsetBefore = $zone->getOffset($wallClock->subDay());
        $offsetAfter = $zone->getOffset($wallClock->addDay());

        $matches = collect([$offsetBefore, $offsetAfter])
            ->map(fn (int $offset): array => ['offset' => $offset, 'instant' => $wallClock->subSeconds($offset)])
            ->filter(fn (array $candidate): bool => $zone->getOffset($candidate['instant']) === $candidate['offset'])
            ->sortBy(fn (array $candidate): int => $candidate['instant']->getTimestamp());

        // No match: the clock skipped this time. The offset before the change moves it forward by what was skipped.
        return $matches->first()['instant'] ?? $wallClock->subSeconds($offsetBefore);
    }
}
