<?php

namespace App\Modules\AiBridge\Mock\Writers;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\MockJob;
use App\Modules\AiBridge\Mock\MockOutcome;
use Carbon\CarbonImmutable;

/**
 * Mock of `w_part2` for `queue:part2` (CT-19 §3, CT-10, CT-15). Writes `recommendations` and one option per solved request,
 * and finishes the `solver_runs` row with the per-request `result_detail`.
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

        $requests = [];
        $solved = 0;

        foreach ($requestIds as $requestId) {
            $plan = in_array($requestId, $wanted, true) ? $this->plan($requestId) : null;

            if ($plan === null) {
                $requests[] = $this->unsolved($requestId, in_array($requestId, $wanted, true) ? null : 'MAX_LOA');

                continue;
            }

            $recommendationId = $this->recommendation($job, $requestId, $plan, $source);
            $requests[] = [
                'request_id' => $requestId,
                'outcome' => $source === 'FIFO' ? 'FIFO_FALLBACK' : 'SOLVED',
                'purpose' => 'INITIAL',
                'recommendation_id' => $recommendationId,
                'options_count' => 1,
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

    public function fail(MockJob $job, string $errorCategory): MockOutcome
    {
        $this->finishRun($job, [
            'status' => 'ERROR',
            'result_detail' => json_encode([
                'outcome' => 'GENERATION_FAILED',
                'failure_reason' => ['error_category' => $errorCategory, 'message' => 'Mock worker failed on purpose'],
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
     * What the row of a recommendation needs, or null when the mock cannot find it.
     *
     * @return array{terminal_id: int, proposal_id: int, berth_id: int, start: CarbonImmutable}|null
     */
    private function plan(int $requestId): ?array
    {
        $terminalId = $this->db()->table('berthing_requests')->where('id', $requestId)->value('requested_terminal_id');
        $proposal = $this->db()->table('entry_window_proposals')
            ->join('feasible_windows', 'feasible_windows.id', '=', 'entry_window_proposals.confirmed_window_id')
            ->where('entry_window_proposals.berthing_request_id', $requestId)->where('entry_window_proposals.status', 'CONFIRMED')
            ->first(['entry_window_proposals.id', 'feasible_windows.window_start']);
        $berthId = $terminalId === null ? null : $this->db()->table('berth_terminals')
            ->join('berths', 'berths.id', '=', 'berth_terminals.berth_id')
            ->where('berth_terminals.terminal_id', $terminalId)->where('berths.status', 'ACTIVE')->orderBy('berths.id')->value('berths.id');

        if ($terminalId === null || $proposal === null || $berthId === null) {
            return null;
        }

        return [
            'terminal_id' => (int) $terminalId,
            'proposal_id' => (int) $proposal->id,
            'berth_id' => (int) $berthId,
            'start' => CarbonImmutable::parse($proposal->window_start, 'UTC'),
        ];
    }

    /**
     * @param  array{terminal_id: int, proposal_id: int, berth_id: int, start: CarbonImmutable}  $plan
     */
    private function recommendation(MockJob $job, int $requestId, array $plan, string $source): int
    {
        $recommendationId = $this->db()->table('recommendations')->insertGetId([
            'solver_run_id' => $job->runId,
            'berthing_request_id' => $requestId,
            'terminal_id' => $plan['terminal_id'],
            'entry_window_proposal_id' => $plan['proposal_id'],
            'status' => 'PENDING_REVIEW',
            'source' => $source,
            'purpose' => 'INITIAL',
            'generated_at' => $this->db()->raw('UTC_TIMESTAMP()'),
        ]);

        $this->db()->table('recommendation_options')->insert([
            'recommendation_id' => $recommendationId,
            'terminal_id' => $plan['terminal_id'],
            'option_rank' => 1,
            'berth_id' => $plan['berth_id'],
            'planned_start' => $plan['start']->format('Y-m-d H:i:s'),
            'planned_end' => $plan['start']->addHours(self::SERVICE_HOURS)->format('Y-m-d H:i:s'),
            'service_time_method' => 'FORMULA',
            'service_time_p50_hours' => self::SERVICE_HOURS,
            'delay_risk' => 0.1,
            'objective_score' => $source === 'AI' ? 100 : null,
        ]);

        return $recommendationId;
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
