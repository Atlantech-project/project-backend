<?php

namespace App\Modules\Baplie\Services;

use App\Modules\Baplie\Support\BaplieHeader;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Vessel;
use Illuminate\Validation\ValidationException;

/**
 * Which berthing request an uploaded BAPLIE file belongs to when staff do not choose one (P3-H2, FR-BQ-02, DEC-64): the
 * vessel by the IMO number in the file header, else by its call sign, and among that vessel's open requests the one whose
 * carrier voyage number is one of the file's voyages. The ETA is not used. Exactly one match links the file; none or
 * several refuse with 422 on `berthing_request_id`, and staff choose the request.
 */
class BaplieRequestMatcher
{
    /**
     * @throws ValidationException 422 `errors.baplie_files.no_matching_request` or `errors.baplie_files.several_matching_requests`.
     */
    public function match(BaplieHeader $header): int
    {
        $vesselIds = $this->vesselIds($header);

        if ($vesselIds === [] || $header->voyages === []) {
            $this->refuse('no_matching_request');
        }

        $requestIds = BerthingRequest::query()
            ->whereIn('vessel_id', $vesselIds)
            ->whereIn('carrier_voyage_number', $header->voyages)
            ->whereNotIn('status', BaplieUploadService::CLOSED_REQUEST_STATUSES)
            ->limit(2)
            ->pluck('id');

        return match ($requestIds->count()) {
            0 => $this->refuse('no_matching_request'),
            1 => (int) $requestIds->first(),
            default => $this->refuse('several_matching_requests'),
        };
    }

    /**
     * The vessel of the IMO number when the file has one, otherwise every vessel with the call sign (it is not unique).
     *
     * @return list<int>
     */
    private function vesselIds(BaplieHeader $header): array
    {
        if ($header->imoNumber !== null) {
            return Vessel::query()->where('imo_number', $header->imoNumber)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        if ($header->callSign !== null) {
            return Vessel::query()->where('call_sign', $header->callSign)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        return [];
    }

    /**
     * @throws ValidationException
     */
    private function refuse(string $reason): never
    {
        throw ValidationException::withMessages(['berthing_request_id' => 'errors.baplie_files.'.$reason]);
    }
}
