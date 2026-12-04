<?php

namespace App\Modules\Environment\Http\Resources;

use App\Modules\Environment\Models\TideConstituentSet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One tide constituent set (P2-F5, P-59): its datum, the day it is valid from, whether it is the active set, and how
 * many constituents it holds (the constituents themselves are not listed). The table has no `updated_at`, so there is
 * no `version`: activation is guarded by row locks and the unique `active_key`.
 *
 * @mixin TideConstituentSet
 */
class TideConstituentSetResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'version_label' => $this->version_label,
            'datum_reference' => $this->datum_reference,
            'valid_from' => $this->valid_from->format('Y-m-d'),
            'is_active' => $this->is_active,
            'constituents_count' => $this->whenCounted('tideConstituentsByConstituentSet'),
        ];
    }
}
