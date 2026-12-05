<?php

namespace App\Modules\Baplie\Services;

use App\Modules\Baplie\Support\BaplieHeader;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\PortProfile;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Finding the berthing request of an uploaded file when staff did not choose one (P3-H2, FR-BQ-02, sequence 2.7): the
 * open requests of the vessel with the file's IMO number whose requested arrival is within 24 hours of the file's
 * estimated arrival. Exactly one links the file; anything else asks staff to choose.
 */
class BaplieRequestMatcher
{
    private const int WINDOW_HOURS = 24;

    /**
     * @return int The matched berthing request.
     *
     * @throws ValidationException 422 on `berthing_request_id`: the file lacks the IMO or the arrival, or the matches are
     *                             not exactly one.
     * @throws ApiProblemException 503 while the port has no profile (its time zone reads the file's local time).
     */
    public function requestFor(UploadedFile $file): int
    {
        $header = BaplieHeader::read($file->getRealPath());

        if ($header->imoNumber === null) {
            $this->askForRequest('match_no_imo');
        }

        if ($header->eta === null) {
            $this->askForRequest('match_no_eta');
        }

        $timezone = PortProfile::query()->find(1)?->timezone
            ?? throw new ApiProblemException(ErrorCode::ServiceUnavailable);
        $eta = CarbonImmutable::createFromFormat('Y-m-d H:i', $header->eta, $timezone)->utc();

        $matches = BerthingRequest::query()
            ->whereHas('vessel', fn ($vessel) => $vessel->where('imo_number', $header->imoNumber))
            ->whereNotIn('status', BaplieUploadService::CLOSED_REQUEST_STATUSES)
            ->whereBetween('requested_eta', [$eta->subHours(self::WINDOW_HOURS), $eta->addHours(self::WINDOW_HOURS)])
            ->limit(2)
            ->pluck('id');

        if ($matches->count() !== 1) {
            $this->askForRequest($matches->isEmpty() ? 'match_none' : 'match_several');
        }

        return (int) $matches->first();
    }

    /**
     * @throws ValidationException always.
     */
    private function askForRequest(string $reason): never
    {
        throw ValidationException::withMessages(['berthing_request_id' => 'errors.baplie_files.'.$reason]);
    }
}
