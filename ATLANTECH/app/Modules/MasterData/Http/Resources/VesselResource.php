<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\MasterData\Models\Vessel;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A vessel (P3-G1; P3-H7 edits it). Dimensions are JSON numbers in metres.
 *
 * @mixin Vessel
 */
class VesselResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'imo_number' => $this->imo_number,
            'name' => $this->name,
            'vessel_type_id' => (int) $this->vessel_type_id,
            'loa' => (float) $this->loa,
            'beam' => (float) $this->beam,
            'max_draft' => (float) $this->max_draft,
            'net_tonnage' => $this->net_tonnage === null ? null : (int) $this->net_tonnage,
            'moulded_depth' => $this->moulded_depth === null ? null : (float) $this->moulded_depth,
            'call_sign' => $this->call_sign,
            'flag_state' => $this->flag_state,
            'version' => VersionToken::of($this->resource),
        ];
    }
}
