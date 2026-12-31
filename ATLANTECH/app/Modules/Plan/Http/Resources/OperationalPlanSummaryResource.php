<?php

namespace App\Modules\Plan\Http\Resources;

use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the plans list (P-39): the plan, its request, vessel, terminal, and the berth with its planned time. The
 * components are not here: they are the plan details (`OperationalPlanResource`).
 *
 * @mixin OperationalPlan
 */
class OperationalPlanSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $berthingRequest = $this->berthingRequest;
        $berthing = $this->berthComponent;

        return [
            'id' => $this->id,
            'version' => VersionToken::of($this->resource),
            'status' => $this->status,
            'berthing_request' => [
                'id' => $berthingRequest->id,
                'status' => $berthingRequest->status,
                'carrier_voyage_number' => $berthingRequest->carrier_voyage_number,
            ],
            'vessel' => [
                'id' => $berthingRequest->vessel->id,
                'imo_number' => $berthingRequest->vessel->imo_number,
                'name' => $berthingRequest->vessel->name,
            ],
            'terminal' => [
                'id' => $berthingRequest->requestedTerminal->id,
                'code' => $berthingRequest->requestedTerminal->code,
                'name' => $berthingRequest->requestedTerminal->name,
            ],
            'berth' => $berthing === null ? null : [
                'id' => $berthing->berth->id,
                'code' => $berthing->berth->code,
                'name' => $berthing->berth->name,
            ],
            'planned_start' => $berthing?->planned_start,
            'planned_end' => $berthing?->planned_end,
            'confirmed_by' => [
                'id' => $this->confirmedBy->id,
                'name' => $this->confirmedBy->name,
            ],
            'confirmed_at' => $this->confirmed_at,
        ];
    }
}
