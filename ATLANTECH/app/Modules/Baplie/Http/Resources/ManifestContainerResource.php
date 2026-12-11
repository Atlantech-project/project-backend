<?php

namespace App\Modules\Baplie\Http\Resources;

use App\Modules\Baplie\Models\ContainerManifestEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One manifest line of the ACTIVE file of a request (P3-H4, P-33). Commercially sensitive (NFR-SEC-7): the controller
 * sends it only to Port Authority Staff and the owning terminal.
 *
 * @mixin ContainerManifestEntry
 */
class ManifestContainerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $oog = [
            'front_cm' => $this->oog_over_front_cm,
            'back_cm' => $this->oog_over_back_cm,
            'right_cm' => $this->oog_over_right_cm,
            'left_cm' => $this->oog_over_left_cm,
            'height_cm' => $this->oog_over_height_cm,
        ];

        return [
            'id' => $this->id,
            'baplie_file_id' => (int) $this->baplie_file_id,
            'container_number' => $this->container->container_number,
            'size_type' => [
                'code' => $this->container->sizeType->code,
                'length_ft' => $this->container->sizeType->length_ft,
                'is_high_cube' => $this->container->sizeType->is_high_cube,
                'type_group' => $this->container->sizeType->type_group,
                'is_reefer' => $this->container->sizeType->is_reefer,
                'teu_factor' => (float) $this->container->sizeType->teu_factor,
            ],
            'full_empty' => $this->full_empty,
            'weight_kg' => $this->weight_kg,
            'imdg_class' => $this->imdg_class,
            'reefer_set_temperature' => $this->reefer_set_temperature === null ? null : (float) $this->reefer_set_temperature,
            'stowage' => ['bay' => $this->stowage_bay, 'row' => $this->stowage_row, 'tier' => $this->stowage_tier],
            'port_of_load' => $this->port_of_load,
            'port_of_discharge' => $this->port_of_discharge,
            'oog' => count(array_filter($oog, fn (?int $value): bool => $value !== null)) === 0 ? null : $oog,
        ];
    }
}
