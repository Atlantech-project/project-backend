<?php

namespace App\Modules\AiBridge\Mock\Writers;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * The berths, tugs and pilots of one mock solve. A tug or a pilot is used only when it is available for its job interval
 * (DEC-32 rules 1 to 4): the job overlaps no confirmed plan, no option 1 of a pending recommendation of a request outside
 * this solve, and no option 1 already picked in it.
 */
class Part2Resources
{
    /** @var list<array{kind: string, id: int, start: CarbonImmutable, end: CarbonImmutable}> */
    private array $held = [];

    private readonly string $timezone;

    /**
     * @param  list<int>  $requestIds  The requests of this solve; their pending versions hold nothing (DEC-32 rule 5).
     */
    public function __construct(private readonly ConnectionInterface $db, private readonly array $requestIds)
    {
        $this->timezone = (string) ($db->table('port_profiles')->value('timezone') ?? 'UTC');
    }

    /**
     * Keeps what option 1 of a request uses away from the other requests of the same solve.
     *
     * @param  list<int>  $tugIds
     */
    public function hold(int $berthId, array $tugIds, ?int $pilotId, CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $jobEnd): void
    {
        $this->held[] = ['kind' => 'berth', 'id' => $berthId, 'start' => $start, 'end' => $end];

        foreach ($tugIds as $tugId) {
            $this->held[] = ['kind' => 'tug', 'id' => $tugId, 'start' => $start, 'end' => $jobEnd];
        }

        if ($pilotId !== null) {
            $this->held[] = ['kind' => 'pilot', 'id' => $pilotId, 'start' => $start, 'end' => $jobEnd];
        }
    }

    /**
     * The ACTIVE berths of a terminal: the free ones first. A held berth is still offered, so a demo with one berth gets
     * its scenario; the confirm step refuses the clash.
     *
     * @return list<object{id: int, code: string}>
     */
    public function berths(int $terminalId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $busy = $this->busy('berth', $start, $end);

        return $this->db->table('berth_terminals')->join('berths', 'berths.id', '=', 'berth_terminals.berth_id')
            ->where('berth_terminals.terminal_id', $terminalId)->where('berths.status', 'ACTIVE')->orderBy('berths.id')
            ->get(['berths.id', 'berths.code'])
            ->sortBy(fn (object $berth): int => $busy->contains((int) $berth->id) ? 1 : 0)
            ->values()->all();
    }

    /**
     * Up to `$count` available tugs that pull at least `$minBollardPull` tonnes (DEC-20), strongest last.
     *
     * @return list<int>
     */
    public function tugs(int $count, float $minBollardPull, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $busy = $this->busy('tug', $start, $end);
        $onShift = $this->onShift('tug_master_schedules', 'tug_master_user_id', $start, $end);

        return $this->db->table('tugboats')
            ->join('tug_master_profiles', 'tug_master_profiles.assigned_tugboat_id', '=', 'tugboats.id')
            ->join('users', 'users.id', '=', 'tug_master_profiles.user_id')
            ->whereNotIn('tugboats.status', ['MAINTENANCE', 'INACTIVE'])
            ->where('tugboats.tug_power_unit', 'BOLLARD_PULL_TONNES')->where('tugboats.tug_power', '>=', $minBollardPull)
            ->where('users.is_active', true)
            ->whereIn('users.id', $this->holders('TUG_MASTER'))
            ->whereIn('users.id', $onShift)
            ->whereNotIn('tugboats.id', $busy)
            ->orderBy('tugboats.tug_power')->orderBy('tugboats.id')
            ->limit($count)->pluck('tugboats.id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * The first available pilot whose rank may take the vessel's length, or null.
     */
    public function pilot(?float $loa, CarbonImmutable $start, CarbonImmutable $end): ?int
    {
        $id = $this->db->table('pilot_profiles')
            ->join('users', 'users.id', '=', 'pilot_profiles.user_id')
            ->leftJoin('pilot_rank_limits', 'pilot_rank_limits.pilot_rank', '=', 'pilot_profiles.pilot_rank')
            ->where('users.is_active', true)
            ->whereIn('users.id', $this->holders('MARINE_PILOT'))
            ->whereIn('users.id', $this->onShift('pilot_schedules', 'pilot_user_id', $start, $end))
            ->whereNotIn('users.id', $this->busy('pilot', $start, $end))
            ->when($loa !== null, fn ($query) => $query->where(fn ($limit) => $limit->whereNull('pilot_rank_limits.max_vessel_loa')->orWhere('pilot_rank_limits.max_vessel_loa', '>=', $loa)))
            ->orderBy('users.id')->value('users.id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @return list<int> The users who hold the role now.
     */
    private function holders(string $role): array
    {
        return $this->db->table('user_role_assignments')->where('role', $role)->whereNull('active_to')
            ->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * The users with a shift that covers the whole job. Shift dates and times are port local; a shift that ends at or
     * before its start ends the next day.
     *
     * @return list<int>
     */
    private function onShift(string $table, string $userColumn, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $localDay = $start->setTimezone($this->timezone);

        return $this->db->table($table)->join('port_shifts', 'port_shifts.id', '=', "{$table}.port_shift_id")
            ->whereBetween("{$table}.shift_date", [$localDay->subDay()->toDateString(), $localDay->toDateString()])
            ->get(["{$table}.{$userColumn} as user_id", "{$table}.shift_date", 'port_shifts.start_time', 'port_shifts.end_time'])
            ->filter(function (object $shift) use ($start, $end): bool {
                $day = substr((string) $shift->shift_date, 0, 10);
                $from = CarbonImmutable::parse("{$day} {$shift->start_time}", $this->timezone);
                $to = CarbonImmutable::parse("{$day} {$shift->end_time}", $this->timezone);

                if ($to->lessThanOrEqualTo($from)) {
                    $to = $to->addDay();
                }

                return $from->lessThanOrEqualTo($start) && $to->greaterThanOrEqualTo($end);
            })
            ->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->values()->all();
    }

    /**
     * The berths, tugs or pilots taken over an interval. Intervals are half-open.
     *
     * @param  'berth'|'tug'|'pilot'  $kind
     * @return Collection<int, int>
     */
    private function busy(string $kind, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        [$from, $to] = [$start->utc()->format('Y-m-d H:i:s'), $end->utc()->format('Y-m-d H:i:s')];

        $planned = $this->db->table('plan_components as pc')
            ->join('operational_plans as plan', 'plan.id', '=', 'pc.operational_plan_id')
            ->join('recommendation_options as chosen', 'chosen.id', '=', 'plan.recommendation_option_id')
            ->where('plan.status', 'CONFIRMED')->where('pc.component_type', strtoupper($kind))
            ->where('pc.planned_start', '<', $to)->where('pc.planned_end', '>', $from)
            ->pluck($this->db->raw(match ($kind) {
                'berth' => 'pc.berth_id',
                'tug' => 'pc.tugboat_id',
                'pilot' => 'COALESCE(pc.assigned_user_id, chosen.pilot_user_id) as pilot_id',
            }));

        $proposed = $this->db->table('recommendation_options as o')
            ->join('recommendations as r', 'r.id', '=', 'o.recommendation_id')
            ->whereIn('r.status', ['PENDING_REVIEW', 'MODIFIED_BY_STAFF'])->where('o.option_rank', 1)
            ->whereNotIn('r.berthing_request_id', $this->requestIds);

        $proposed = match ($kind) {
            'berth' => $proposed->where('o.planned_start', '<', $to)->where('o.planned_end', '>', $from)->pluck('o.berth_id'),
            'tug' => $proposed->join('recommendation_option_tugs as t', 't.option_id', '=', 'o.id')
                ->whereRaw('COALESCE(t.planned_start, o.planned_start) < ? AND COALESCE(t.planned_end, o.planned_end) > ?', [$to, $from])
                ->pluck('t.tugboat_id'),
            'pilot' => $proposed->whereRaw('COALESCE(o.pilot_start, o.planned_start) < ? AND COALESCE(o.pilot_end, o.planned_end) > ?', [$to, $from])
                ->pluck('o.pilot_user_id'),
        };

        $held = collect($this->held)
            ->filter(fn (array $hold): bool => $hold['kind'] === $kind && $hold['start']->lessThan($end) && $hold['end']->greaterThan($start))
            ->pluck('id');

        return $planned->concat($proposed)->concat($held)->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values();
    }
}
