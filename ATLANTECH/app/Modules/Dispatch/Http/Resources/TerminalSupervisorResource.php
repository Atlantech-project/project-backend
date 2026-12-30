<?php

namespace App\Modules\Dispatch\Http\Resources;

use App\Modules\Access\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One supervisor the terminal's office may choose (P5-M4): no username and no phone, which are the Port Admin's.
 *
 * @property User $resource
 */
class TerminalSupervisorResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'is_active' => $this->resource->is_active,
            'open_tasks' => (int) $this->resource->getAttribute('open_tasks'),
            'on_shift' => (bool) $this->resource->getAttribute('on_shift'),
        ];
    }
}
