<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\MasterData\Models\ConstraintType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One constraint type (seeded by CT-18, read-only): what a safety constraint limits, its unit and whether the value
 * is a maximum or a minimum (P-59 form). In the list, `has_active_port_wide` says whether a port-wide constraint of the
 * type is in force now (P-59 warns for a hard-limit type without one); it is left out where it was not computed.
 *
 * @mixin ConstraintType
 */
class ConstraintTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'category' => $this->category,
            'unit' => $this->unit,
            'comparator' => $this->comparator,
            'is_hard_safety_limit' => $this->is_hard_safety_limit,
            'description' => $this->description,
            'has_active_port_wide' => $this->when($this->has_active_port_wide !== null, fn () => (bool) $this->has_active_port_wide),
        ];
    }
}
