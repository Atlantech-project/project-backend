<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One confirmed demo plan with its tasks assigned (P5-O1), so the tablet has work to sync before the dispatch screens
 * exist: a fifth request, in `PLAN_CONFIRMED`, with a berth, `pilot.01` and the tug of `tugmaster.01`, for tomorrow. Its yard
 * task starts without a supervisor, as after a real confirmation: the officer or the roster assigns one (P5-M4, P5-M5).
 * Rows are written directly (no events, no audit, no AI jobs). Needs the port, people, tide set and berthing demo
 * seeders. A second run adds nothing.
 */
class DemoPlanSeeder extends Seeder
{
    private const string VOYAGE = '220N';

    private const string IMO = '9074729';

    public function run(): void
    {
        DemoPortSeeder::ensureAllowed();

        DB::transaction(function (): void {
            $typeId = DB::table('vessel_types')->where('code', 'CONTAINER')->value('id');
            DB::table('vessels')->insertOrIgnore([
                'imo_number' => self::IMO, 'name' => 'Nile Pearl', 'vessel_type_id' => $typeId,
                'loa' => 210.00, 'beam' => 30.00, 'max_draft' => 11.50, 'call_sign' => 'SUNP9', 'flag_state' => 'EG',
            ]);
            $vesselId = DB::table('vessels')->where('imo_number', self::IMO)->value('id');

            if (DB::table('berthing_requests')->where('vessel_id', $vesselId)->where('carrier_voyage_number', self::VOYAGE)->exists()) {
                return;
            }

            $staffId = $this->userId('port.staff');
            $pilotId = $this->userId('pilot.01');
            $masterId = $this->userId('tugmaster.01');
            $tugId = DB::table('tug_master_profiles')->where('user_id', $masterId)->value('assigned_tugboat_id');
            $terminalId = DB::table('terminals')->where('code', 'DCT')->value('id');
            $berthId = DB::table('berth_terminals')->join('berths', 'berths.id', '=', 'berth_terminals.berth_id')
                ->where('berth_terminals.terminal_id', $terminalId)->where('berths.status', 'ACTIVE')->orderBy('berths.id')->value('berths.id');

            $now = now()->startOfSecond();
            $start = now()->addDay()->setTime(6, 0);
            $end = $start->copy()->addHours(8);

            $requestId = DB::table('berthing_requests')->insertGetId([
                'vessel_id' => $vesselId, 'requested_terminal_id' => $terminalId, 'source' => 'MANUAL',
                'carrier_voyage_number' => self::VOYAGE, 'submitted_by' => $staffId, 'requested_eta' => $start,
                'arrival_draft' => 11.20, 'block_coefficient' => 0.680, 'gross_tonnage' => 39000,
                'deadweight_tonnes' => 48000, 'loading_container_count' => 200, 'status' => 'PLAN_CONFIRMED',
                'created_at' => $now->copy()->subDays(2),
            ]);

            $from = null;

            foreach (['SUBMITTED', 'PRELIMINARY_APPROVED', 'CUSTOMS_APPROVED', 'ENTRY_WINDOW_CONFIRMED', 'RECOMMENDATION_GENERATED', 'PLAN_CONFIRMED'] as $step => $to) {
                DB::table('berthing_request_status_histories')->insert([
                    'berthing_request_id' => $requestId, 'from_status' => $from, 'to_status' => $to,
                    'changed_by' => $staffId, 'changed_at' => $now->copy()->subDays(2)->addHours($step), 'note' => null,
                ]);
                $from = $to;
            }

            $optionId = $this->seedRecommendation($requestId, $terminalId, $berthId, $pilotId, $tugId, $staffId, $start, $end);
            $planId = DB::table('operational_plans')->insertGetId([
                'berthing_request_id' => $requestId,
                'recommendation_id' => DB::table('recommendation_options')->where('id', $optionId)->value('recommendation_id'),
                'recommendation_option_id' => $optionId, 'status' => 'CONFIRMED', 'confirmed_by' => $staffId, 'confirmed_at' => $now,
            ]);

            $this->component($planId, 'BERTH', ['berth_id' => $berthId], $start, $end);
            $pilotTask = $this->component($planId, 'PILOT', ['assigned_user_id' => $pilotId, 'assigned_by' => $staffId, 'assigned_at' => $now], $start, $end);
            $tugTask = $this->component($planId, 'TUG', ['tugboat_id' => $tugId, 'assigned_user_id' => $masterId, 'assigned_by' => $staffId, 'assigned_at' => $now], $start, $end);

            $this->component($planId, 'TERMINAL_OPS', ['terminal_id' => $terminalId], $start, $end);

            foreach ([$pilotId => $pilotTask, $masterId => $tugTask] as $userId => $componentId) {
                DB::table('notification_logs')->insert([
                    'user_id' => $userId, 'related_entity_type' => 'PLAN_COMPONENT', 'related_entity_id' => $componentId,
                    'type' => 'PLAN_ASSIGNMENT', 'channel' => 'MOBILE', 'status' => 'SENT', 'sent_at' => $now,
                ]);
            }
        });
    }

    private function userId(string $username): int
    {
        return (int) (DB::table('users')->where('username', $username)->value('id')
            ?? throw new \RuntimeException("The demo user {$username} is missing. Run DemoPeopleSeeder first."));
    }

    /**
     * The confirmed entry window, the solve and its one option, which the plan points at.
     */
    private function seedRecommendation(int $requestId, int $terminalId, int $berthId, int $pilotId, int $tugId, int $staffId, \DateTimeInterface $start, \DateTimeInterface $end): int
    {
        $now = now()->startOfSecond();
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
