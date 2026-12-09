<?php

namespace App\Modules\AiBridge\Mock\Writers;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\MockJob;
use App\Modules\AiBridge\Mock\MockOutcome;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Mock of `w_part1` for `queue:part1` (CT-19 §3, CT-15). Writes `forecast_runs` and `tide_prediction_runs` (its own
 * input records), the proposal, its windows and blocked periods, and finishes the `part1_runs` row. The times follow the
 * request's `requested_eta`, so a request always gets the same windows.
 *
 * `NO_FEASIBLE_WINDOW` stores a proposal with no windows and links it from the run, because `blocked_periods.proposal_id`
 * is mandatory (DEC-07 option 1, recommendation agreed; the decision itself is still open).
 */
class Part1Writer extends AbstractRunWriter
{
    private const HORIZON_DAYS = 7;

    public function jobType(): AiJobType
    {
        return AiJobType::Part1Run;
    }

    public function scenarios(): array
    {
        return ['WINDOWS_FOUND', 'NO_FEASIBLE_WINDOW', 'ENV_DATA_UNAVAILABLE', 'FAILED'];
    }

    public function vesselName(MockJob $job): ?string
    {
        return $this->vesselNameOfRequest($this->requestId($job));
    }

    public function write(MockJob $job, string $scenario): ?MockOutcome
    {
        return match ($scenario) {
            'WINDOWS_FOUND' => $this->windowsFound($job),
            'NO_FEASIBLE_WINDOW' => $this->noFeasibleWindow($job),
            'ENV_DATA_UNAVAILABLE' => $this->envDataUnavailable($job),
            default => $this->fail($job, 'INTERNAL_ERROR'),
        };
    }

    public function fail(MockJob $job, string $errorCategory): MockOutcome
    {
        $this->finishRun($job, ['status' => 'FAILED', 'outcome' => null]);

        return MockOutcome::failed($errorCategory, null, ['entry_window_proposal_id' => null]);
    }

    private function windowsFound(MockJob $job): MockOutcome
    {
        $eta = $this->eta($job);
        $proposalId = $this->proposal($job, $eta);

        foreach ([[0, 0.9], [24, 0.8], [48, 0.7]] as [$hours, $confidence]) {
            $this->db()->table('feasible_windows')->insert([
                'proposal_id' => $proposalId,
                'window_start' => $this->time($eta->addHours($hours)),
                'window_end' => $this->time($eta->addHours($hours + 4)),
                'confidence' => $confidence,
            ]);
        }

        $this->blockedPeriod($proposalId, $eta->addHours(4), $eta->addHours(10));
        $this->finishRun($job, ['status' => 'DONE', 'outcome' => 'WINDOWS_FOUND', 'entry_window_proposal_id' => $proposalId]);

        return MockOutcome::done('WINDOWS_FOUND', ['entry_window_proposal_id' => $proposalId]);
    }

    private function noFeasibleWindow(MockJob $job): MockOutcome
    {
        $eta = $this->eta($job);
        $proposalId = $this->proposal($job, $eta);

        $this->blockedPeriod($proposalId, $eta, $eta->addDays(self::HORIZON_DAYS));
        $this->finishRun($job, ['status' => 'DONE', 'outcome' => 'NO_FEASIBLE_WINDOW', 'entry_window_proposal_id' => $proposalId]);

        return MockOutcome::done('NO_FEASIBLE_WINDOW', ['entry_window_proposal_id' => $proposalId]);
    }

    private function envDataUnavailable(MockJob $job): MockOutcome
    {
        $this->finishRun($job, ['status' => 'DONE', 'outcome' => 'ENV_DATA_UNAVAILABLE']);

        return MockOutcome::done('ENV_DATA_UNAVAILABLE', ['entry_window_proposal_id' => null]);
    }

    /**
     * The proposal and the input records it points to: the forecast the job names (MANUAL_DATA) or a new mock one, and a
     * tide run of the active constituent set.
     */
    private function proposal(MockJob $job, CarbonImmutable $eta): int
    {
        $horizonEnd = $this->time($eta->addDays(self::HORIZON_DAYS));

        $forecastRunId = $job->payload['manual_forecast_run_id'] ?? $this->db()->table('forecast_runs')->insertGetId([
            'source' => 'MOCK',
            'pull_type' => 'ON_DEMAND',
            'provider_rank' => 'PRIMARY',
            'berthing_request_id' => $this->requestId($job),
            'status' => 'SUCCESS',
            'pulled_at' => $this->db()->raw('UTC_TIMESTAMP()'),
            'horizon_start' => $this->time($eta),
            'horizon_end' => $horizonEnd,
            'wind_speed_unit' => 'KNOTS',
            'current_speed_unit' => 'KNOTS',
            'visibility_unit' => 'NAUTICAL_MILES',
        ]);

        $constituentSetId = $this->db()->table('tide_constituent_sets')->orderByDesc('is_active')->orderByDesc('id')->value('id')
            ?? throw new RuntimeException('No tide constituent set exists; run the TideConstituentSetSeeder.');

        $tideRunId = $this->db()->table('tide_prediction_runs')->insertGetId([
            'constituent_set_id' => $constituentSetId,
            'computed_at' => $this->db()->raw('UTC_TIMESTAMP()'),
            'horizon_start' => $this->time($eta),
            'horizon_end' => $horizonEnd,
        ]);

        return $this->db()->table('entry_window_proposals')->insertGetId([
            'berthing_request_id' => $this->requestId($job),
            'forecast_run_id' => $forecastRunId,
            'tide_prediction_run_id' => $tideRunId,
            'peak_congestion_score' => 0.35,
            'status' => 'PROPOSED',
            'generated_at' => $this->db()->raw('UTC_TIMESTAMP()'),
        ]);
    }

    private function blockedPeriod(int $proposalId, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $constraintTypeId = $this->db()->table('constraint_types')->where('code', 'MAX_WIND_KN')->value('id')
            ?? $this->db()->table('constraint_types')->orderBy('id')->value('id')
            ?? throw new RuntimeException('No constraint type exists; run the AiSeedSpecSeeder.');

        $this->db()->table('blocked_periods')->insert([
            'proposal_id' => $proposalId,
            'period_start' => $this->time($start),
            'period_end' => $this->time($end),
            'limiting_constraint_type_id' => $constraintTypeId,
        ]);
    }

    private function requestId(MockJob $job): int
    {
        return (int) $job->payload['berthing_request_id'];
    }

    /**
     * The request's requested arrival, on a whole hour, in UTC.
     */
    private function eta(MockJob $job): CarbonImmutable
    {
        $eta = $this->db()->table('berthing_requests')->where('id', $this->requestId($job))->value('requested_eta');

        return CarbonImmutable::parse((string) $eta, 'UTC')->startOfHour();
    }

    private function time(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s');
    }
}
