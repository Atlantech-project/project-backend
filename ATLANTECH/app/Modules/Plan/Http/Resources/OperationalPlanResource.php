<?php

namespace App\Modules\Plan\Http\Resources;

use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An operational plan with its components (P4-L1). `version` is the plan's own token.
 *
 * @mixin OperationalPlan
 */
class OperationalPlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'version' => VersionToken::of($this->resource),
            'status' => $this->status,
            'berthing_request_id' => $this->berthing_request_id,
            'recommendation_id' => $this->recommendation_id,
            'recommendation_option_id' => $this->recommendation_option_id,
            'confirmed_by' => $this->confirmed_by,
            'confirmed_at' => $this->confirmed_at,
            'components' => $this->planComponents->map(fn (PlanComponent $component): array => [
                'id' => $component->id,
                'component_type' => $component->component_type,
                'berth_id' => $component->berth_id,
                'tugboat_id' => $component->tugboat_id,
                'terminal_id' => $component->terminal_id,
                'planned_start' => $component->planned_start,
                'planned_end' => $component->planned_end,
                'reservation_state' => $component->reservation_state,
            ])->values()->all(),
        ];
    }
}
