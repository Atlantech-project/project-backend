<?php

namespace App\Modules\Recommendation\Http\Resources;

use App\Modules\Recommendation\Models\BlockedPeriod;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The result of one Part 1 run (P4-J1, CT-20). `proposal` is null when the run stored none (queued, running, failed or
 * `ENV_DATA_UNAVAILABLE`); `NO_FEASIBLE_WINDOW` has a proposal with blocked periods and no windows (DEC-07).
 *
 * @mixin Part1Run
 */
class Part1ResultResource extends JsonResource
{
    /** Load these on the run before building the resource. */
    public const array RELATIONS = [
        'entryWindowProposal.feasibleWindowsByProposal',
        'entryWindowProposal.blockedPeriodsByProposal.limitingConstraintType',
        'entryWindowProposal.forecastRun',
        'entryWindowProposal.tidePredictionRun.constituentSet',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $proposal = $this->entryWindowProposal;

        return [
            'run' => [
                'id' => $this->id,
                'status' => $this->status,
                'outcome' => $this->outcome,
                'finished_at' => $this->finished_at,
            ],
            'proposal' => $proposal === null ? null : [
                'id' => $proposal->id,
                'version' => VersionToken::of($proposal),
                'status' => $proposal->status,
                'peak_congestion_score' => $proposal->peak_congestion_score === null ? null : (float) $proposal->peak_congestion_score,
                'confirmed_window_id' => $proposal->confirmed_window_id,
            ],
            'windows' => $proposal === null ? [] : $this->windows($proposal),
            'blocked_periods' => $proposal === null ? [] : $this->blockedPeriods($proposal),
            'data_sources' => $proposal === null ? [] : $this->dataSources($proposal),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function windows(EntryWindowProposal $proposal): array
    {
        return $proposal->feasibleWindowsByProposal
            ->sortBy('window_start')
            ->map(fn (FeasibleWindow $window): array => [
                'id' => $window->id,
                'window_start' => $window->window_start,
                'window_end' => $window->window_end,
                'confidence' => $window->confidence === null ? null : (float) $window->confidence,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function blockedPeriods(EntryWindowProposal $proposal): array
    {
        return $proposal->blockedPeriodsByProposal
            ->sortBy('period_start')
            ->map(fn (BlockedPeriod $period): array => [
                'period_start' => $period->period_start,
                'period_end' => $period->period_end,
                'limiting_constraint' => [
                    'id' => $period->limitingConstraintType->id,
                    'code' => $period->limitingConstraintType->code,
                ],
            ])
            ->values()
            ->all();
    }

    /**
     * The weather data and the tide prediction the proposal was computed from, with their age. A tide run has no provider,
     * so its source is the constituent set it was computed with.
     *
     * @return list<array<string, mixed>>
     */
    private function dataSources(EntryWindowProposal $proposal): array
    {
        $forecast = $proposal->forecastRun;
        $tide = $proposal->tidePredictionRun;

        return [
            [
                'kind' => 'FORECAST',
                'source' => $forecast->source,
                'provider_rank' => $forecast->provider_rank,
                'pulled_at' => $forecast->pulled_at,
                'data_stale' => $forecast->data_stale,
            ],
            [
                'kind' => 'TIDE',
                'source' => $tide->constituentSet->version_label,
                'provider_rank' => null,
                'pulled_at' => $tide->computed_at,
                'data_stale' => false,
            ],
        ];
    }
}
