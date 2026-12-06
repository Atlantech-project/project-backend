<?php

namespace App\Modules\Berthing\Http\Resources;

use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestStatusHistory;
use App\Modules\MasterData\Http\Resources\VesselResource;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A berthing request (P3-G1, P-35; P3-G4 lists it). `vessel` and `cargo` are present when loaded; `requested_terminal`
 * and `submitter` too, for the P-34 columns "requested terminal" and "created by" (P3-G4). `status_history` is the
 * timeline of one request (P-36, P3-G3), oldest first.
 *
 * @mixin BerthingRequest
 */
class BerthingRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'source' => $this->source,
            'requested_terminal_id' => (int) $this->requested_terminal_id,
            'requested_eta' => $this->requested_eta,
            'arrival_draft' => (float) $this->arrival_draft,
            'departure_draft' => $this->departure_draft === null ? null : (float) $this->departure_draft,
            'previous_port' => $this->previous_port,
            'next_port' => $this->next_port,
            'block_coefficient' => (float) $this->block_coefficient,
            'gross_tonnage' => (int) $this->gross_tonnage,
            'deadweight_tonnes' => (int) $this->deadweight_tonnes,
            'loading_container_count' => $this->loading_container_count,
            'egmsw_trip_number' => $this->external_reference,
            'carrier_voyage_number' => $this->carrier_voyage_number,
            'submitted_by' => $this->submitted_by === null ? null : (int) $this->submitted_by,
            'created_at' => $this->created_at,
            'version' => VersionToken::of($this->resource),
            'vessel' => VesselResource::make($this->whenLoaded('vessel')),
            'cargo' => BerthingRequestCargoResource::collection($this->whenLoaded('berthingRequestCargos')),
            'requested_terminal' => $this->whenLoaded('requestedTerminal', fn (): array => [
                'id' => $this->requestedTerminal->id,
                'code' => $this->requestedTerminal->code,
                'name' => $this->requestedTerminal->name,
            ]),
            'submitter' => $this->whenLoaded('submittedBy', fn (): array => [
                'id' => $this->submittedBy->id,
                'name' => $this->submittedBy->name,
            ]),
            'status_history' => $this->whenLoaded('berthingRequestStatusHistories', fn () => $this->berthingRequestStatusHistories
                ->sortBy([['changed_at', 'asc'], ['id', 'asc']])
                ->map(fn (BerthingRequestStatusHistory $change): array => [
                    'from_status' => $change->from_status,
                    'to_status' => $change->to_status,
                    'changed_at' => $change->changed_at,
                    'note' => $change->note,
                    'changed_by' => $change->changedBy === null ? null : ['id' => $change->changedBy->id, 'name' => $change->changedBy->name],
                ])->values()),
        ];
    }
}
