<?php

namespace App\Modules\MasterData\Services;

use App\Modules\Access\Services\TerminalSupervisors;
use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Models\TerminalSupervisorSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Which port shift runs at a time, and which supervisors of a terminal are on it (P5-M5). It remembers what it read, so use one
 * instance per request or per run.
 */
class SupervisorsOnShift
{
    /** @var Collection<int, PortShift>|null */
    private ?Collection $shifts = null;

    private ?string $timezone = null;

    /** @var array<string, list<int>> */
    private array $onShift = [];

    public function __construct(private readonly TerminalSupervisors $supervisors) {}

    /**
     * The end of the shift that covers the time or, between two shifts, the start of the next one. Null when no shift is active.
     */
    public function shiftEndAfter(CarbonInterface $time): ?CarbonImmutable
    {
        $worked = $this->shiftAt($time);

        if ($worked !== null) {
            return $worked->interval->end;
        }

        $localDay = CarbonImmutable::instance($time)->setTimezone($this->timezone);

        return collect([$localDay, $localDay->addDay()])
            ->crossJoin($this->shifts)
            ->map(fn (array $pair): CarbonImmutable => ShiftInterval::of($pair[0]->toDateString(), $pair[1], $this->timezone)->start)
            ->filter(fn (CarbonImmutable $start): bool => $start->greaterThan($time))
            ->sort()->first();
    }

    /**
     * Null when no active shift covers the time. A shift includes its start and not its end, so consecutive shifts never both match.
     */
    public function shiftAt(CarbonInterface $time): ?WorkedShift
    {
        $this->timezone ??= PortClock::timezone();
        $this->shifts ??= PortShift::query()->where('is_active', true)->orderBy('id')->get();
        $localDay = CarbonImmutable::instance($time)->setTimezone($this->timezone);

        // A night shift that covers the time may have begun on the day before.
        foreach ([$localDay->toDateString(), $localDay->subDay()->toDateString()] as $date) {
            foreach ($this->shifts as $shift) {
                $interval = ShiftInterval::of($date, $shift, $this->timezone);

                if ($interval->start->lessThanOrEqualTo($time) && $interval->end->greaterThan($time)) {
                    return new WorkedShift($shift, $date, $interval);
                }
            }
        }

        return null;
    }

    /**
     * Only people who may still be chosen: an entry of a deactivated or moved supervisor covers nothing.
     *
     * @return list<int>
     */
    public function userIds(int $terminalId, ?WorkedShift $worked): array
    {
        if ($worked === null) {
            return [];
        }

        return $this->onShift["{$terminalId}|{$worked->date}|{$worked->shift->id}"] ??= $this->supervisors->of($terminalId)
            ->whereIn('id', TerminalSupervisorSchedule::query()->select('supervisor_user_id')
                ->where('terminal_id', $terminalId)
                ->where('shift_date', $worked->date)
                ->where('port_shift_id', $worked->shift->id))
            ->orderBy('id')->pluck('id')->all();
    }
}
