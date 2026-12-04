<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\MasterData\Enums\SafetyConstraintState;
use App\Modules\MasterData\Models\SafetyConstraint;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One safety constraint (P2-F5, P-59). A null scope field does not narrow it (no terminal = port-wide); `value` is in
 * the type's unit; the period is `[active_from, active_to)` in UTC and `active_to` null never ends. `state` is
 * computed against now. The type comes nested when loaded.
 *
 * @mixin SafetyConstraint
 */
class SafetyConstraintResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'constraint_type_id' => $this->constraint_type_id,
            'constraint_type' => new ConstraintTypeResource($this->whenLoaded('constraintType')),
            'terminal_id' => $this->terminal_id,
            'berth_id' => $this->berth_id,
            'vessel_type_id' => $this->vessel_type_id,
            'imdg_class' => $this->imdg_class,
            'equipment_category_id' => $this->equipment_category_id,
            'value' => (float) $this->value,
            'active_from' => $this->active_from,
            'active_to' => $this->active_to,
            'state' => SafetyConstraintState::of($this->active_from, $this->active_to, now()),
            'created_by' => $this->created_by,
            'version' => VersionToken::of($this->resource),
        ];
    }
}
