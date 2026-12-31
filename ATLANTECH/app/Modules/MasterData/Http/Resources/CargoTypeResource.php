<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\MasterData\Models\CargoType;
use App\Modules\MasterData\Models\TerminalCargoType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A cargo type reference row (CT-18) for the cargo lines of the P-35 form (BE-LK1). `terminal_ids` are the terminals
 * that handle the type (`terminal_cargo_types`), active or not, ascending: a cargo line for any other terminal is
 * refused with `errors.berthing_requests.cargo_type_not_handled`. `is_dangerous` is true when the type has an IMDG class.
 *
 * @mixin CargoType
 */
class CargoTypeResource extends JsonResource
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
            'category' => $this->category,
            'imdg_class' => $this->imdg_class,
            'is_dangerous' => $this->imdg_class !== null,
            'terminal_ids' => $this->terminalCargoTypes
                ->map(fn (TerminalCargoType $handled): int => (int) $handled->terminal_id)
                ->sort()
                ->values(),
        ];
    }
}
