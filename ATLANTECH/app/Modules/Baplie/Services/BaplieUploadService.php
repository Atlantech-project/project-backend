<?php

namespace App\Modules\Baplie\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Enums\BaplieParseSource;
use App\Modules\AiBridge\Messages\BaplieParseMessage;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Baplie\Enums\BaplieFileParseStatus;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Enums\BaplieParseRunSource;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Uploading a BAPLIE file (P3-H1, FR-BQ-01, FR-BQ-03, CT-12): the file goes on the `baplie` volume at
 * `{berthing_request_id}/{sha256}.{ext}`, then the `baplie_files` row (STAGED, PENDING), its QUEUED parse run and their
 * audit rows are stored in one transaction, or none of them. After the commit the C-04 parse job is sent once (P3-H3).
 */
class BaplieUploadService
{
    /**
     * Same list as the requests that no longer block a new one in `BerthingRequestService` (H1-Q6).
     */
    private const array CLOSED_REQUEST_STATUSES = [
        BerthingRequestStatus::Completed,
        BerthingRequestStatus::Rejected,
        BerthingRequestStatus::Cancelled,
        BerthingRequestStatus::PlanCancelled,
    ];

    public function __construct(
        private readonly AuditService $audit,
        private readonly AiJobPublisher $publisher,
    ) {}

    private const string DUPLICATE_FILE = 'duplicate_file';

    private const string PARSE_PENDING = 'parse_pending';

    /**
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ValidationException 422 when the berthing request is closed.
     * @throws ApiProblemException 409 CONFLICT for the same file on the same request, or while another file of the request waits for its parse.
     */
    public function upload(UploadedFile $file, int $berthingRequestId, User $actor, string $route): BaplieFile
    {
        $hash = hash_file('sha256', $file->getRealPath());
        $path = $this->storeOnVolume($file, $berthingRequestId, $hash);

        try {
            $outcome = $this->audit->transaction(fn (): BaplieFile|string => $this->record($file, $berthingRequestId, $hash, $path, $actor));
        } catch (UniqueConstraintViolationException) {
            $outcome = self::DUPLICATE_FILE;
        } catch (Throwable $exception) {
            $this->discardUnusedFile($berthingRequestId, $path);

            throw $exception;
        }

        if (is_string($outcome)) {
            $this->discardUnusedFile($berthingRequestId, $path);
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, $outcome, $actor->id, $actor->username, 'berthing_requests', $berthingRequestId);

            throw new ApiProblemException(ErrorCode::Conflict, __('errors.baplie_files.'.$outcome));
        }

        return $outcome;
    }

    /**
     * The checks and the inserts, under a lock on the request so two uploads for it run one after the other.
     *
     * @return BaplieFile|string The new file, or the reason of a 409.
     *
     * @throws ValidationException
     */
    private function record(UploadedFile $file, int $berthingRequestId, string $hash, string $path, User $actor): BaplieFile|string
    {
        $berthingRequest = BerthingRequest::query()->lockForUpdate()->findOrFail($berthingRequestId);

        if (in_array($berthingRequest->status, self::CLOSED_REQUEST_STATUSES, true)) {
            throw ValidationException::withMessages(['berthing_request_id' => 'errors.baplie_files.request_closed']);
        }

        if ($this->hasLiveCopy($berthingRequest->id, $hash)) {
            return self::DUPLICATE_FILE;
        }

        if ($this->hasFileWaitingForParse($berthingRequest->id)) {
            return self::PARSE_PENDING;
        }

        if (! Storage::disk('baplie')->exists($path)) {
            $this->storeOnVolume($file, $berthingRequestId, $hash);
        }

        $baplieFile = BaplieFile::query()->create([
            'vessel_id' => $berthingRequest->vessel_id,
            'berthing_request_id' => $berthingRequest->id,
            'uploaded_by' => $actor->id,
            'file_hash_sha256' => $hash,
            'storage_path' => $path,
            'uploaded_at' => now(),
        ]);

        $parseRun = BaplieParseRun::query()->create([
            'baplie_file_id' => $baplieFile->id,
            'source' => BaplieParseRunSource::File,
            'triggered_by' => $actor->id,
            'queued_at' => now(),
        ]);

        $this->audit->recordCreated($baplieFile->refresh(), $actor->id);
        $this->audit->recordCreated($parseRun->refresh(), $actor->id);

        DB::afterCommit(fn () => $this->sendParseJob($parseRun, $actor));

        return $baplieFile;
    }

    /**
     * Asks the EDI parser to read the file (CT-12). Runs after the commit, so a failure is only reported: the upload
     * is already stored, and its run stays QUEUED for the re-queue sweeper (P3-I2).
     */
    private function sendParseJob(BaplieParseRun $parseRun, User $actor): void
    {
        try {
            $this->publisher->publish(BaplieParseMessage::make($parseRun->id, $parseRun->baplie_file_id, BaplieParseSource::File, $actor->id));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * A copy that is not WITHDRAWN has a `live_hash_key` (FR-BQ-03).
     */
    private function hasLiveCopy(int $berthingRequestId, string $hash): bool
    {
        return BaplieFile::query()
            ->where('berthing_request_id', $berthingRequestId)
            ->where('live_hash_key', $hash)
            ->exists();
    }

    /**
     * One parse at a time per request (CT-12). A withdrawn file no longer counts.
     */
    private function hasFileWaitingForParse(int $berthingRequestId): bool
    {
        return BaplieFile::query()
            ->where('berthing_request_id', $berthingRequestId)
            ->where('parse_status', BaplieFileParseStatus::Pending)
            ->where('status', '!=', BaplieFileStatus::Withdrawn)
            ->exists();
    }

    /**
     * Called before the transaction so the request lock is not held during the write. `record()` calls it again under
     * the lock only when a failed parallel upload removed the file.
     */
    private function storeOnVolume(UploadedFile $file, int $berthingRequestId, string $hash): string
    {
        $name = $hash.'.'.strtolower($file->getClientOriginalExtension());

        return Storage::disk('baplie')->putFileAs((string) $berthingRequestId, $file, $name);
    }

    /**
     * Deletes the file unless a row (an earlier copy, live or withdrawn) already uses the same path. Runs under the same
     * request lock as `record()`, so it cannot remove a file that a parallel upload of the same bytes is about to commit:
     * that upload either committed first (its row keeps the file) or writes the file again under the lock. A failure here
     * is only reported: it must not replace the upload's own error or skip the 409 and its audit row.
     */
    private function discardUnusedFile(int $berthingRequestId, string $path): void
    {
        try {
            DB::transaction(function () use ($berthingRequestId, $path): void {
                BerthingRequest::query()->lockForUpdate()->find($berthingRequestId);

                if (! BaplieFile::query()->where('storage_path', $path)->exists()) {
                    Storage::disk('baplie')->delete($path);
                }
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
