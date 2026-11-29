<?php

namespace App\Modules\Berthing\Http\Resources;

use App\Modules\Berthing\Models\BerthingRequestCargo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One cargo line of a berthing request.
 *
 * @mixin BerthingRequestCargo
 */
class BerthingRequestCargoResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'cargo_type_id' => (int) $this->cargo_type_id,
            'operation' => $this->operation,
            'quantity' => (float) $this->quantity,
            'quantity_unit' => $this->quantity_unit,
        ];
    }
}
