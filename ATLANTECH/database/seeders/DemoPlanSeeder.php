<?php

namespace Database\Seeders;

use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Two demo requests in `PLAN_CONFIRMED`, each with its plan (P5-O1):
 *
 * - Nile Pearl 220N, for tomorrow, so the tablet has work to sync before the dispatch screens exist: a berth, `pilot.01` and
 *   the tug of `tugmaster.01`. Its yard task starts without a supervisor, as after a real confirmation: the officer or the
 *   roster assigns one (P5-M4, P5-M5).
 * - Lotus Wave 221N, from the day before, with every task `DONE` and the vessel still at the berth: its departure can be
 *   recorded (P5-O4). It has its own pilot, tug and master, so nothing of it shows up as open work on Nile Pearl's tablets.
 *
 * Rows are written directly (no events, no audit, no AI jobs). Needs the port, people, tide set and berthing demo
 * seeders. A second run adds nothing.
 */
class DemoPlanSeeder extends Seeder
{
    private const array NILE_PEARL = [
        'imo' => '9074729', 'name' => 'Nile Pearl', 'call_sign' => 'SUNP9', 'voyage' => '220N',
        'pilot' => 'pilot.01', 'tug_master' => 'tugmaster.01', 'supervisor' => null, 'start_day' => 1,
    ];

    private const array LOTUS_WAVE = [
        'imo' => '9176187', 'name' => 'Lotus Wave', 'call_sign' => 'SULW3', 'voyage' => '221N',
        'pilot' => 'pilot.02', 'tug_master' => 'tugmaster.02', 'supervisor' => 'terminal.supervisor', 'start_day' => -1,
    ];

    public function run(): void
    {
        DemoPortSeeder::ensureAllowed();

        foreach ([self::LOTUS_WAVE, self::NILE_PEARL] as $call) {
            $this->seedCall($call);
        }
    }

    /**
     * @param  array{imo: string, name: string, call_sign: string, voyage: string, pilot: string, tug_master: string, supervisor: string|null, start_day: int}  $call  With a `supervisor`, every task is `DONE`.
     */
    private function seedCall(array $call): void
    {
        DB::transaction(function () use ($call): void {
            $typeId = DB::table('vessel_types')->where('code', 'CONTAINER')->value('id');
            DB::table('vessels')->insertOrIgnore([
                'imo_number' => $call['imo'], 'name' => $call['name'], 'vessel_type_id' => $typeId,
                'loa' => 210.00, 'beam' => 30.00, 'max_draft' => 11.50, 'call_sign' => $call['call_sign'], 'flag_state' => 'EG',
            ]);
            $vesselId = DB::table('vessels')->where('imo_number', $call['imo'])->value('id');

            if (DB::table('berthing_requests')->where('vessel_id', $vesselId)->where('carrier_voyage_number', $call['voyage'])->exists()) {
                return;
            }

            $staffId = $this->userId('port.staff');
            $pilotId = $this->userId($call['pilot']);
            $masterId = $this->userId($call['tug_master']);
            $tugId = DB::table('tug_master_profiles')->where('user_id', $masterId)->value('assigned_tugboat_id');
            $terminalId = DB::table('terminals')->where('code', 'DCT')->value('id');
            $berthId = DB::table('berth_terminals')->join('berths', 'berths.id', '=', 'berth_terminals.berth_id')
                ->where('berth_terminals.terminal_id', $terminalId)->where('berths.status', 'ACTIVE')->orderBy('berths.id')->value('berths.id');

            $now = now()->startOfSecond();
            $start = now()->addDays($call['start_day'])->setTime(6, 0);
            $end = $start->copy()->addHours(8);
            $confirmedAt = $start->isFuture() ? $now : $start->copy()->subDay();
            $requestedAt = $confirmedAt->copy()->subDays(2);

            $requestId = DB::table('berthing_requests')->insertGetId([
                'vessel_id' => $vesselId, 'requested_terminal_id' => $terminalId, 'source' => 'MANUAL',
                'carrier_voyage_number' => $call['voyage'], 'submitted_by' => $staffId, 'requested_eta' => $start,
                'arrival_draft' => 11.20, 'block_coefficient' => 0.680, 'gross_tonnage' => 39000,
                'deadweight_tonnes' => 48000, 'loading_container_count' => 200, 'status' => 'PLAN_CONFIRMED',
                'created_at' => $requestedAt,
            ]);

            $from = null;

            foreach (['SUBMITTED', 'PRELIMINARY_APPROVED', 'CUSTOMS_APPROVED', 'ENTRY_WINDOW_CONFIRMED', 'RECOMMENDATION_GENERATED', 'PLAN_CONFIRMED'] as $step => $to) {
                DB::table('berthing_request_status_histories')->insert([
                    'berthing_request_id' => $requestId, 'from_status' => $from, 'to_status' => $to,
                    'changed_by' => $staffId, 'changed_at' => $requestedAt->copy()->addHours($step), 'note' => null,
                ]);
                $from = $to;
            }

            $optionId = $this->seedRecommendation($requestId, $terminalId, $berthId, $pilotId, $tugId, $staffId, $start, $end, $confirmedAt);
            $planId = DB::table('operational_plans')->insertGetId([
                'berthing_request_id' => $requestId,
                'recommendation_id' => DB::table('recommendation_options')->where('id', $optionId)->value('recommendation_id'),
                'recommendation_option_id' => $optionId, 'status' => 'CONFIRMED', 'confirmed_by' => $staffId, 'confirmed_at' => $confirmedAt,
            ]);

            $this->component($planId, 'BERTH', ['berth_id' => $berthId], $start, $end);
            $pilotTask = $this->component($planId, 'PILOT', ['assigned_user_id' => $pilotId, 'assigned_by' => $staffId, 'assigned_at' => $confirmedAt], $start, $end);
            $tugTask = $this->component($planId, 'TUG', ['tugboat_id' => $tugId, 'assigned_user_id' => $masterId, 'assigned_by' => $staffId, 'assigned_at' => $confirmedAt], $start, $end);

            $supervisorId = $call['supervisor'] === null ? null : $this->userId($call['supervisor']);
            $yardTask = $this->component($planId, 'TERMINAL_OPS', [
                'terminal_id' => $terminalId, 'assigned_user_id' => $supervisorId, 'assigned_at' => $supervisorId === null ? null : $confirmedAt,
            ], $start, $end);

            if ($supervisorId !== null) {
                $this->finish($pilotTask, 'PILOT', $pilotId, $start, $start->copy()->addHours(2));
                $this->finish($tugTask, 'TUG', $masterId, $start, $start->copy()->addHours(2));
                $this->finish($yardTask, 'TERMINAL_OPS', $supervisorId, $start->copy()->addHours(2), $end);
            }

            foreach ([$pilotId => $pilotTask, $masterId => $tugTask] as $userId => $componentId) {
                DB::table('notification_logs')->insert([
                    'user_id' => $userId, 'related_entity_type' => 'PLAN_COMPONENT', 'related_entity_id' => $componentId,
                    'type' => 'PLAN_ASSIGNMENT', 'channel' => 'MOBILE', 'status' => 'SENT', 'sent_at' => $confirmedAt,
                ]);
            }
        });
    }

    /**
     * The two reports of the field user, so the task is `DONE`.
     */
    private function finish(int $componentId, string $type, int $userId, \DateTimeInterface $startedAt, \DateTimeInterface $doneAt): void
    {
        foreach (['STARTED' => $startedAt, 'DONE' => $doneAt] as $status => $at) {
            DB::table('actual_status_updates')->insert([
                'client_event_id' => (string) Str::uuid(), 'plan_component_id' => $componentId, 'component_type' => $type, 'reported_by' => $userId,
                'status' => $status, 'reported_at' => $at, 'client_sent_at' => $at, 'received_at' => $at, 'sync_source' => 'TABLET',
            ]);
        }
    }

    private function userId(string $username): int
    {
        return (int) (DB::table('users')->where('username', $username)->value('id')
            ?? throw new \RuntimeException("The demo user {$username} is missing. Run DemoPeopleSeeder first."));
    }

    /**
     * The confirmed entry window, the solve and its one option, which the plan points at.
     */
    private function seedRecommendation(int $requestId, int $terminalId, int $berthId, int $pilotId, int $tugId, int $staffId, \DateTimeInterface $start, \DateTimeInterface $end, CarbonInterface $now): int
    {
        $forecastId = DB::table('forecast_runs')->insertGetId([
            'source' => 'demo-seed', 'pull_type' => 'SCHEDULED', 'status' => 'SUCCESS', 'pulled_at' => $now,
            'wind_speed_unit' => 'KNOTS', 'current_speed_unit' => 'KNOTS', 'visibility_unit' => 'NAUTICAL_MILES',
        ]);
        $tideId = DB::table('tide_prediction_runs')->insertGetId([
            'constituent_set_id' => DB::table('tide_constituent_sets')->orderBy('id')->value('id')
                ?? throw new \RuntimeException('No tide constituent set. Run DemoTideSetSeeder first.'),
            'computed_at' => $now, 'horizon_start' => $now, 'horizon_end' => $now->copy()->addDays(7),
        ]);
        $proposalId = DB::table('entry_window_proposals')->insertGetId([
            'berthing_request_id' => $requestId, 'forecast_run_id' => $forecastId, 'tide_prediction_run_id' => $tideId,
            'status' => 'PROPOSED', 'generated_at' => $now,
        ]);
        $windowId = DB::table('feasible_windows')->insertGetId(['proposal_id' => $proposalId, 'window_start' => $start, 'window_end' => $end]);
        DB::table('entry_window_proposals')->where('id', $proposalId)->update(['status' => 'CONFIRMED', 'confirmed_window_id' => $windowId, 'confirmed_by' => $staffId, 'confirmed_at' => $now]);

        $runId = DB::table('solver_runs')->insertGetId([
            'trigger_type' => 'NEW_REQUEST', 'horizon_start' => $now, 'horizon_end' => $now->copy()->addDays(3), 'status' => 'OPTIMAL',
            'solver_version' => 'demo-seed', 'queued_at' => $now, 'started_at' => $now, 'finished_at' => $now, 'result_handled_at' => $now,
        ]);
        $recommendationId = DB::table('recommendations')->insertGetId([
            'solver_run_id' => $runId, 'berthing_request_id' => $requestId, 'terminal_id' => $terminalId,
            'entry_window_proposal_id' => $proposalId, 'status' => 'CONFIRMED', 'source' => 'AI', 'purpose' => 'INITIAL', 'generated_at' => $now,
        ]);
        $optionId = DB::table('recommendation_options')->insertGetId([
            'recommendation_id' => $recommendationId, 'terminal_id' => $terminalId, 'option_rank' => 1, 'berth_id' => $berthId,
            'planned_start' => $start, 'planned_end' => $end, 'pilot_user_id' => $pilotId,
            'service_time_method' => 'FORMULA', 'service_time_p50_hours' => 8,
        ]);
        DB::table('recommendation_option_tugs')->insert(['option_id' => $optionId, 'tugboat_id' => $tugId]);

        return $optionId;
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function component(int $planId, string $type, array $columns, \DateTimeInterface $start, \DateTimeInterface $end): int
    {
        return DB::table('plan_components')->insertGetId([
            'operational_plan_id' => $planId, 'component_type' => $type, 'planned_start' => $start, 'planned_end' => $end, ...$columns,
        ]);
    }
}
