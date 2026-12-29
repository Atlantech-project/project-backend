<?php

namespace App\Modules\Recommendation\Http\Resources;

use App\Modules\MasterData\Services\PortClock;
use App\Modules\Recommendation\Enums\RationaleFactorType;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Recommendation\Models\RecommendationOptionTug;
use App\Modules\Recommendation\Models\RecommendationRationaleFactor;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\RationaleRenderer;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One recommendation version of a request with the latest solve that included the request (P4-K2, CT-20). The version is
 * null when none was ever written. `run` and `binding_constraints` always describe the latest solve, also when an older
 * version is still current (FR-RC-15).
 *
 * @mixin SolverRun
 */
class RecommendationResource extends JsonResource
{
    /** Load these on the recommendation before building the resource. */
    public const array RELATIONS = [
        'recommendationOptions.berth',
        'recommendationOptions.rationaleTemplate',
        'recommendationOptions.recommendationOptionTugsByOption',
        'recommendationOptions.recommendationRationaleFactorsByOption.constraintType',
        'recommendationOptions.recommendationRationaleFactorsByOption.objectiveTerm',
    ];

    /**
     * @param  Collection<int, Recommendation>  $versions  Oldest first.
     */
    public function __construct(
        SolverRun $run,
        private readonly int $berthingRequestId,
        private readonly ?Recommendation $recommendation,
        private readonly Collection $versions,
    ) {
        parent::__construct($run);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $result = $this->requestResult();
        $version = $this->recommendation;

        return [
            'run' => [
                'id' => $this->id,
                'status' => $this->status,
                'outcome' => $this->outcome($result),
                'reason_code' => $result['reason_code'] ?? null,
            ],
            'recommendation_id' => $version?->id,
            'version' => $version === null ? null : VersionToken::of($version),
            'version_no' => $version === null ? null : $this->versionNo($version),
            'status' => $version?->status,
            'source' => $version?->source,
            'purpose' => $version?->purpose,
            'binding_constraints' => $result['binding_constraints'] ?? [],
            'options' => $version === null ? [] : $this->options($version),
            'versions' => $this->versionList(),
        ];
    }

    /**
     * The entry of this request in `result_detail.requests[]` (CT-10).
     *
     * @return array<string, mixed>|null
     */
    private function requestResult(): ?array
    {
        return collect($this->result_detail['requests'] ?? [])->firstWhere('request_id', $this->berthingRequestId);
    }

    /**
     * @param  array<string, mixed>|null  $result
     */
    private function outcome(?array $result): ?string
    {
        return $result['outcome'] ?? ($this->status === SolverRunStatus::Error ? 'GENERATION_FAILED' : null);
    }

    private function versionNo(Recommendation $version): int
    {
        return $this->versions->search(fn (Recommendation $candidate): bool => $candidate->is($version)) + 1;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function versionList(): array
    {
        return $this->versions
            ->map(fn (Recommendation $version, int $index): array => [
                'recommendation_id' => $version->id,
                'version_no' => $index + 1,
                'status' => $version->status,
                'source' => $version->source,
                'purpose' => $version->purpose,
                'generated_at' => $version->generated_at,
            ])
            ->reverse()
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function options(Recommendation $version): array
    {
        $timezone = PortClock::timezone();

        return $version->recommendationOptions
            ->sortBy('option_rank')
            ->map(fn (RecommendationOption $option): array => [
                'id' => $option->id,
                'rank' => $option->option_rank,
                'berth' => ['id' => $option->berth->id, 'code' => $option->berth->code],
                'planned_start' => $option->planned_start,
                'planned_end' => $option->planned_end,
                'pilot' => $option->pilot_user_id === null ? null : ['id' => $option->pilot_user_id],
                'tugs' => $option->recommendationOptionTugsByOption
                    ->sortBy('tugboat_id')
                    ->map(fn (RecommendationOptionTug $tug): array => ['id' => $tug->tugboat_id])
                    ->values()
                    ->all(),
                'service_time_method' => $option->service_time_method,
                'service_time_p50_hours' => (float) $option->service_time_p50_hours,
                'service_time_p90_hours' => $option->service_time_p90_hours === null ? null : (float) $option->service_time_p90_hours,
                'delay_risk' => $option->delay_risk === null ? null : (float) $option->delay_risk,
                'objective_score' => $option->objective_score === null ? null : (float) $option->objective_score,
                'rationale' => RationaleRenderer::render($option->rationaleTemplate, $option->rationale_params, $timezone),
                'factors' => $this->factors($option),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function factors(RecommendationOption $option): array
    {
        return $option->recommendationRationaleFactorsByOption
            ->sortBy([['display_order', 'asc'], ['id', 'asc']])
            ->map(fn (RecommendationRationaleFactor $factor): array => [
                'type' => $factor->factor_type,
                'code' => $factor->factor_type === RationaleFactorType::Constraint ? $factor->constraintType->code : $factor->objectiveTerm->code,
                'value' => $factor->factor_value === null ? null : (float) $factor->factor_value,
            ])
            ->values()
            ->all();
    }
}
