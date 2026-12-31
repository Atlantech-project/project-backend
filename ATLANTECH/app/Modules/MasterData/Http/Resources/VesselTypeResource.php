<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\MasterData\Models\VesselType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A vessel type reference row (CT-18), for the vessel block of the P-35 form (BE-LK1).
 *
 * @mixin VesselType
 */
class VesselTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
        ];
    }
}
