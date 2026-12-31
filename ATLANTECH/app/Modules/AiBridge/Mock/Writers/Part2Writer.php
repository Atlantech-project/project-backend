<?php

namespace App\Modules\AiBridge\Mock\Writers;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\MockJob;
use App\Modules\AiBridge\Mock\MockOutcome;
use App\Modules\AiBridge\Mock\MockRunFailed;
use Carbon\CarbonImmutable;

/**
 * Mock of `w_part2` for `queue:part2` (CT-19 §3, CT-10, CT-15). Writes `recommendations` with their options, tugs, pilot
 * and rationale, and finishes the `solver_runs` row with the per-request `result_detail`.
 *
 * An AI recommendation has up to `solver_options_per_request` options, one hour apart inside the confirmed window; a FIFO
 * one has a single option. Templates follow the INT-Q4 rule of the real worker. Like the real worker, the run fails
 * before any write when a template is not seeded (`CONFIGURATION_ERROR`).
 *
 * A new `INITIAL` version replaces the current one of its request in the same transaction. When that one is confirmed, the
 * whole solve is rolled back (`PRECONDITION_FAILED`, CT-10 v1.3). A request that is not solved keeps its version.
 *
 * A request can be solved only when the mock finds what the row needs: the confirmed entry window of the request (its
 * `entry_window_proposal_id`) and an ACTIVE berth of the requested terminal. A request without them is
 * `NO_FEASIBLE_PLAN` with the matching binding constraint (`ENTRY_WINDOW` or `BERTH_UNAVAILABLE`), so the run-level outcome
 * is worked out from what was really written: a solve where nothing could be written is `NO_FEASIBLE_PLAN`, and a
 * `PARTIALLY_SOLVED` scenario with one request is `SOLVED`.
 */
class Part2Writer extends AbstractRunWriter
{
    private const SERVICE_HOURS = 8;

    private const JOB_HOURS = 2;

    private const RESOURCE_COST = 100;

    private const TEMPLATES = ['BERTH_BEST_NO_WAIT', 'BERTH_BEST_WAIT', 'BERTH_ALT_WAIT', 'BERTH_ALT_RESOURCES', 'BERTH_FIFO', 'BERTH_REPLAN'];

    private const TERMS = ['WAITING_TIME', 'RESOURCE_COST'];

    public function jobType(): AiJobType
    {
        return AiJobType::Part2Solve;
    }

    public function scenarios(): array
    {
        return ['SOLVED', 'PARTIALLY_SOLVED', 'FIFO_FALLBACK', 'NO_FEASIBLE_PLAN', 'GENERATION_FAILED'];
    }

    public function vesselName(MockJob $job): ?string
    {
        return $this->vesselNameOfRequest($this->requestIds($job)[0] ?? null);
    }

    public function write(MockJob $job, string $scenario): ?MockOutcome
    {
        if ($scenario === 'GENERATION_FAILED') {
            return $this->fail($job, 'INTERNAL_ERROR');
        }

        $requestIds = $this->requestIds($job);
        $wanted = match ($scenario) {
            'NO_FEASIBLE_PLAN' => [],
            'PARTIALLY_SOLVED' => array_slice($requestIds, 0, 1),
            default => $requestIds,
        };
        $source = $scenario === 'FIFO_FALLBACK' ? 'FIFO' : 'AI';
        $replanned = $this->replannedIds($job);

        $templates = $this->db()->table('rationale_templates')->whereIn('code', self::TEMPLATES)->where('is_active', true)
            ->get(['id', 'code', 'template_text'])->keyBy('code')->all();
        $terms = $this->db()->table('objective_terms')->whereIn('code', self::TERMS)->pluck('id', 'code')->all();

        if ($wanted !== [] && (count($templates) < count(self::TEMPLATES) || count($terms) < count(self::TERMS))) {
            return $this->fail($job, 'CONFIGURATION_ERROR', 'Rationale templates or objective terms are not seeded');
        }

        $resources = new Part2Resources($this->db(), $requestIds);
        $requests = [];
        $solved = 0;

        foreach ($requestIds as $requestId) {
            $plan = in_array($requestId, $wanted, true) ? $this->plan($requestId) : null;

            if ($plan === null) {
                $requests[] = $this->unsolved($requestId, in_array($requestId, $wanted, true) ? null : 'MAX_LOA');

                continue;
            }

            $purpose = in_array($requestId, $replanned, true) ? 'DELAY_REPLAN' : 'INITIAL';
            $options = $this->options($resources, $plan, $source, $purpose);

            if ($purpose === 'INITIAL') {
                $this->replaceCurrentVersion($requestId);
            }

            $recommendationId = $this->recommendation($job, $requestId, $plan, $source, $purpose);
            $this->writeOptions($recommendationId, $plan, $options, $source, $templates, $terms);
            $requests[] = [
                'request_id' => $requestId,
                'outcome' => $source === 'FIFO' ? 'FIFO_FALLBACK' : 'SOLVED',
                'purpose' => $purpose,
                'recommendation_id' => $recommendationId,
                'options_count' => count($options),
                'binding_constraints' => [],
            ];
            $solved++;
        }

        $outcome = match (true) {
            $source === 'FIFO' => 'FIFO_FALLBACK',
            $solved === 0 => 'NO_FEASIBLE_PLAN',
            $solved < count($requestIds) => 'PARTIALLY_SOLVED',
            default => 'SOLVED',
        };

        $failure = $source === 'FIFO' ? ['error_category' => 'TIMEOUT', 'message' => 'Mock solver reached its time limit without a feasible solution'] : null;

        $this->finishRun($job, [
            'status' => match ($outcome) {
                'NO_FEASIBLE_PLAN' => 'INFEASIBLE',
                'FIFO_FALLBACK' => 'ERROR',
                default => 'OPTIMAL',
            },
            'objective_value' => $solved > 0 && $source === 'AI' ? 100 * $solved : null,
            'solve_time_ms' => 1200,
            'result_detail' => json_encode(['outcome' => $outcome, 'failure_reason' => $failure, 'requests' => $requests], JSON_THROW_ON_ERROR),
        ]);

        return $source === 'FIFO'
            ? MockOutcome::done('FIFO_FALLBACK', [], 'TIMEOUT')
            : MockOutcome::done($outcome);
    }

    public function fail(MockJob $job, string $errorCategory, ?string $message = null): MockOutcome
    {
        $message ??= $errorCategory === 'PRECONDITION_FAILED'
            ? 'The current recommendation of a request can no longer be replaced'
            : 'Mock worker failed on purpose';

        $this->finishRun($job, [
            'status' => 'ERROR',
            'result_detail' => json_encode([
                'outcome' => 'GENERATION_FAILED',
                'failure_reason' => ['error_category' => $errorCategory, 'message' => $message],
                'requests' => [],
            ], JSON_THROW_ON_ERROR),
        ]);

        return MockOutcome::failed($errorCategory, 'GENERATION_FAILED');
    }

    /**
     * @return list<int> Every request of every trigger, once, in order.
     */
    private function requestIds(MockJob $job): array
    {
        $ids = [];

        foreach ($job->payload['triggers'] ?? [] as $trigger) {
            foreach ($trigger['berthing_request_ids'] ?? [] as $id) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<int> The requests of a delay re-plan: their new version sits next to the confirmed one (CT-10).
     */
    private function replannedIds(MockJob $job): array
    {
        $ids = [];

        foreach ($job->payload['triggers'] ?? [] as $trigger) {
            if (($trigger['trigger_type'] ?? null) === 'REPLAN') {
                array_push($ids, ...array_map(intval(...), $trigger['berthing_request_ids'] ?? []));
            }
        }

        return $ids;
    }

    /**
     * The guarded update of CT-10 v1.3. A `CONFIRMED` version is read as current and never replaced, also when the plan was
     * confirmed after the read: the update sees the latest status.
     *
     * @throws MockRunFailed
     */
    private function replaceCurrentVersion(int $requestId): void
    {
        $previousId = $this->db()->table('recommendations')->where('berthing_request_id', $requestId)->where('purpose', 'INITIAL')
            ->whereIn('status', ['PENDING_REVIEW', 'MODIFIED_BY_STAFF', 'CONFIRMED'])->value('id');

        if ($previousId === null) {
            return;
        }

        $replaced = $this->db()->table('recommendations')->where('id', $previousId)
            ->whereIn('status', ['PENDING_REVIEW', 'MODIFIED_BY_STAFF'])->update(['status' => 'REPLACED']);

        if ($replaced === 0) {
            throw MockRunFailed::versionNotReplaceable($requestId, (int) $previousId);
        }
    }

    /**
     * What the rows of a recommendation need, or null when the mock cannot find it.
     *
     * @return array{terminal_id: int, proposal_id: int, vessel: string, loa: ?float, window_start: CarbonImmutable, window_end: CarbonImmutable}|null
     */
    private function plan(int $requestId): ?array
    {
        $request = $this->db()->table('berthing_requests')->join('vessels', 'vessels.id', '=', 'berthing_requests.vessel_id')
            ->where('berthing_requests.id', $requestId)
            ->first(['berthing_requests.requested_terminal_id', 'vessels.name', 'vessels.loa']);
        $proposal = $this->db()->table('entry_window_proposals')
            ->join('feasible_windows', 'feasible_windows.id', '=', 'entry_window_proposals.confirmed_window_id')
            ->where('entry_window_proposals.berthing_request_id', $requestId)->where('entry_window_proposals.status', 'CONFIRMED')
            ->first(['entry_window_proposals.id', 'feasible_windows.window_start', 'feasible_windows.window_end']);
        $terminalId = $request?->requested_terminal_id;

        if ($terminalId === null || $proposal === null || ! $this->db()->table('berth_terminals')
            ->join('berths', 'berths.id', '=', 'berth_terminals.berth_id')
            ->where('berth_terminals.terminal_id', $terminalId)->where('berths.status', 'ACTIVE')->exists()) {
            return null;
        }

        return [
            'terminal_id' => (int) $terminalId,
            'proposal_id' => (int) $proposal->id,
            'vessel' => (string) $request->name,
            'loa' => $request->loa === null ? null : (float) $request->loa,
            'window_start' => CarbonImmutable::parse($proposal->window_start, 'UTC'),
            'window_end' => CarbonImmutable::parse($proposal->window_end, 'UTC'),
        ];
    }

    /**
     * The ranked options of one request. Option 3 uses one tug more than option 1 when one is free, so both kinds of
     * alternative can be seen.
     *
     * @param  array{terminal_id: int, proposal_id: int, vessel: string, loa: ?float, window_start: CarbonImmutable, window_end: CarbonImmutable}  $plan
     * @return list<array{berth: object{id: int, code: string}, start: CarbonImmutable, tugs: list<int>, pilot: ?int, template: string, waiting: int}>
     */
    private function options(Part2Resources $resources, array $plan, string $source, string $purpose): array
    {
        $wanted = $source === 'FIFO' ? 1 : $this->optionsPerRequest();
        [$tugCount, $minPull] = match (true) {
            $plan['loa'] !== null && $plan['loa'] <= 60 => [1, 10.0],
            $plan['loa'] !== null && $plan['loa'] <= 122 => [2, 10.0],
            $plan['loa'] !== null && $plan['loa'] <= 200 => [2, 17.0],
            $plan['loa'] !== null && $plan['loa'] > 280 => [4, 25.0],
            default => [2, 25.0],
        };

        $options = [];

        for ($rank = 1; $rank <= $wanted; $rank++) {
            $start = $plan['window_start']->addHours($rank - 1);

            if ($rank > 1 && $start->greaterThan($plan['window_end'])) {
                break;
            }

            $jobEnd = $start->addHours(self::JOB_HOURS);
            $berths = $resources->berths($plan['terminal_id'], $start, $start->addHours(self::SERVICE_HOURS));
            $tugs = $resources->tugs($rank === 3 ? $tugCount + 1 : $tugCount, $minPull, $start, $jobEnd);
            $waiting = ($rank - 1) * 60;

            $options[] = [
                'berth' => $berths[($rank - 1) % count($berths)],
                'start' => $start,
                'tugs' => $tugs,
                'pilot' => $resources->pilot($plan['loa'], $start, $jobEnd),
                'template' => match (true) {
                    $source === 'FIFO' => 'BERTH_FIFO',
                    $purpose === 'DELAY_REPLAN' => 'BERTH_REPLAN',
                    $rank === 1 => $waiting === 0 ? 'BERTH_BEST_NO_WAIT' : 'BERTH_BEST_WAIT',
                    count($tugs) !== count($options[0]['tugs']) => 'BERTH_ALT_RESOURCES',
                    default => 'BERTH_ALT_WAIT',
                },
                'waiting' => $waiting,
            ];
        }

        $best = $options[0];
        $resources->hold((int) $best['berth']->id, $best['tugs'], $best['pilot'], $best['start'], $best['start']->addHours(self::SERVICE_HOURS), $best['start']->addHours(self::JOB_HOURS));

        return $options;
    }

    private function optionsPerRequest(): int
    {
        $value = $this->db()->table('port_settings')->where('setting_key', 'solver_options_per_request')->value('setting_value');

        return max(1, min(3, (int) ($value ?? 3)));
    }

    /**
     * @param  array{terminal_id: int, proposal_id: int, vessel: string, loa: ?float, window_start: CarbonImmutable, window_end: CarbonImmutable}  $plan
     */
    private function recommendation(MockJob $job, int $requestId, array $plan, string $source, string $purpose): int
    {
        return $this->db()->table('recommendations')->insertGetId([
            'solver_run_id' => $job->runId,
            'berthing_request_id' => $requestId,
            'terminal_id' => $plan['terminal_id'],
            'entry_window_proposal_id' => $plan['proposal_id'],
            'status' => 'PENDING_REVIEW',
            'source' => $source,
            'purpose' => $purpose,
            'generated_at' => $this->db()->raw('UTC_TIMESTAMP()'),
        ]);
    }

    /**
     * Writes the options with their tugs and, for AI options, their factors: the share of the score of each objective
     * term, largest first (the real worker's order).
     *
     * @param  array{terminal_id: int, proposal_id: int, vessel: string, loa: ?float, window_start: CarbonImmutable, window_end: CarbonImmutable}  $plan
     * @param  list<array{berth: object{id: int, code: string}, start: CarbonImmutable, tugs: list<int>, pilot: ?int, template: string, waiting: int}>  $options
     * @param  array<string, object{id: int, template_text: string}>  $templates
     * @param  array<string, int>  $terms
     */
    private function writeOptions(int $recommendationId, array $plan, array $options, string $source, array $templates, array $terms): void
    {
        foreach ($options as $index => $option) {
            $start = $option['start'];
            $jobEnd = $start->addHours(self::JOB_HOURS);
            $template = $templates[$option['template']];

            $optionId = $this->db()->table('recommendation_options')->insertGetId([
                'recommendation_id' => $recommendationId,
                'terminal_id' => $plan['terminal_id'],
                'option_rank' => $index + 1,
                'berth_id' => $option['berth']->id,
                'planned_start' => $start->format('Y-m-d H:i:s'),
                'planned_end' => $start->addHours(self::SERVICE_HOURS)->format('Y-m-d H:i:s'),
                'pilot_user_id' => $option['pilot'],
                'pilot_start' => $option['pilot'] === null ? null : $start->format('Y-m-d H:i:s'),
                'pilot_end' => $option['pilot'] === null ? null : $jobEnd->format('Y-m-d H:i:s'),
                'service_time_method' => 'FORMULA',
                'service_time_p50_hours' => self::SERVICE_HOURS,
                'delay_risk' => 0.1 + 0.05 * $index,
                'objective_score' => $source === 'AI' ? self::RESOURCE_COST + $option['waiting'] : null,
                'rationale_template_id' => $template->id,
                'rationale_params' => $this->params($plan, $option, $template->template_text),
            ]);

            foreach ($option['tugs'] as $tugId) {
                $this->db()->table('recommendation_option_tugs')->insert([
                    'option_id' => $optionId,
                    'tugboat_id' => $tugId,
                    'planned_start' => $start->format('Y-m-d H:i:s'),
                    'planned_end' => $jobEnd->format('Y-m-d H:i:s'),
                ]);
            }

            if ($source === 'AI') {
                $shares = ['RESOURCE_COST' => self::RESOURCE_COST, 'WAITING_TIME' => $option['waiting']];
                arsort($shares);
                $order = 0;

                foreach ($shares as $code => $value) {
                    $this->db()->table('recommendation_rationale_factors')->insert([
                        'option_id' => $optionId,
                        'factor_type' => 'OBJECTIVE_TERM',
                        'objective_term_id' => $terms[$code],
                        'factor_value' => $value,
                        'display_order' => ++$order,
                    ]);
                }
            }
        }
    }

    /**
     * The values of the placeholders the template uses (CT-18 section 6); times are UTC, ISO 8601.
     *
     * @param  array{terminal_id: int, proposal_id: int, vessel: string, loa: ?float, window_start: CarbonImmutable, window_end: CarbonImmutable}  $plan
     * @param  array{berth: object{id: int, code: string}, start: CarbonImmutable, tugs: list<int>, pilot: ?int, template: string, waiting: int}  $option
     */
    private function params(array $plan, array $option, string $templateText): string
    {
        $values = [
            'vessel' => $plan['vessel'],
            'berth' => $option['berth']->code,
            'etb' => $option['start']->format('Y-m-d\TH:i:s\Z'),
            'waiting_minutes' => $option['waiting'],
            'tug_count' => count($option['tugs']),
            'window_start' => $plan['window_start']->format('Y-m-d\TH:i:s\Z'),
            'window_end' => $plan['window_end']->format('Y-m-d\TH:i:s\Z'),
        ];
        preg_match_all('/\{(\w+)\}/', $templateText, $used);

        return json_encode(array_intersect_key($values, array_flip($used[1])), JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function unsolved(int $requestId, ?string $structural): array
    {
        $constraint = $structural !== null
            ? ['kind' => 'STRUCTURAL', 'constraint_type_code' => $structural, 'detail' => 'Mock scenario: no berth accepts this vessel']
            : ['kind' => 'STRUCTURAL', 'constraint_type_code' => $this->missingInput($requestId), 'detail' => 'Mock worker found no confirmed entry window or ACTIVE berth for this request'];

        return [
            'request_id' => $requestId,
            'outcome' => 'NO_FEASIBLE_PLAN',
            'purpose' => 'INITIAL',
            'recommendation_id' => null,
            'options_count' => 0,
            'binding_constraints' => [$constraint],
        ];
    }

    private function missingInput(int $requestId): string
    {
        $confirmed = $this->db()->table('entry_window_proposals')->where('berthing_request_id', $requestId)->where('status', 'CONFIRMED')->exists();

        return $confirmed ? 'BERTH_UNAVAILABLE' : 'ENTRY_WINDOW';
    }
}
