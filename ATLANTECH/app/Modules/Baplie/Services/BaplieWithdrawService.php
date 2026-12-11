<?php

namespace App\Modules\Baplie\Services;

use App\Modules\Access\Models\User;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Validation\ValidationException;

/**
 * Withdrawing a BAPLIE file uploaded by mistake (P3-H5, FR-BQ-12, sequence 2.8). Nothing is deleted: the row becomes
 * `WITHDRAWN` and the file stays on the volume, where a later upload of the same bytes shares its path. When the file was
 * `ACTIVE`, the latest `REPLACED` file of the request becomes `ACTIVE` again.
 */
class BaplieWithdrawService
{
    /** A file that has been in use: only these can have been read by a plan. */
    private const array USED_STATUSES = [BaplieFileStatus::Active, BaplieFileStatus::Replaced];

    private const string USED_BY_PLAN = 'used_by_plan';

    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ValidationException 422 when the file is already withdrawn.
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT when a confirmed plan used the file.
     */
    public function withdraw(BaplieFile $baplieFile, string $version, User $actor, string $route): BaplieFile
    {
        $outcome = $this->audit->transaction(function () use ($baplieFile, $version, $actor): BaplieFile|string {
            // The request first, as the upload does: uploads and withdrawals of one request wait for each other.
            $berthingRequest = BerthingRequest::query()->lockForUpdate()->findOrFail($baplieFile->berthing_request_id);
            $locked = VersionToken::lockAndAssert($baplieFile, $version);

            if ($locked->status === BaplieFileStatus::Withdrawn) {
                throw ValidationException::withMessages(['status' => 'errors.baplie_files.already_withdrawn']);
            }

            // No plan holds a file id: while the request's plan is confirmed, a file that has been in use is kept.
            if ($berthingRequest->status === BerthingRequestStatus::PlanConfirmed && in_array($locked->status, self::USED_STATUSES, true)) {
                return self::USED_BY_PLAN;
            }

            $wasActive = $locked->status === BaplieFileStatus::Active;

            // Withdrawn first: a request has one ACTIVE file (`active_request_key`).
            $locked->update(['status' => BaplieFileStatus::Withdrawn]);
            $this->audit->recordUpdated($locked, $actor->id);

            if ($wasActive) {
                $this->reactivatePrevious($locked, $actor->id);
            }

            return $locked->refresh();
        });

        if (is_string($outcome)) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, $outcome, $actor->id, $actor->username, $baplieFile->getTable(), $baplieFile->id);

            throw ApiProblemException::conflict('errors.baplie_files.'.$outcome);
        }

        return $outcome;
    }

    private function reactivatePrevious(BaplieFile $withdrawn, int $actorId): void
    {
        $previous = BaplieFile::query()
            ->where('berthing_request_id', $withdrawn->berthing_request_id)
            ->where('status', BaplieFileStatus::Replaced)
            ->orderByDesc('uploaded_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if ($previous === null) {
            return;
        }

        $previous->update(['status' => BaplieFileStatus::Active]);
        $this->audit->recordUpdated($previous, $actorId);
    }
}
