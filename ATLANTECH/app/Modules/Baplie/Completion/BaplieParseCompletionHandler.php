<?php

namespace App\Modules\Baplie\Completion;

use App\Modules\AiBridge\Completion\CompletionHandler;
use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\RunOutcome;
use App\Modules\Baplie\Enums\BaplieFileParseStatus;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Enums\BaplieParseRunOutcome;
use App\Modules\Baplie\Events\BaplieFileActivated;
use App\Modules\Baplie\Events\BaplieParseFinished;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Shared\Audit\AuditService;
use Illuminate\Support\Facades\Log;

/**
 * BAPLIE_PARSE completions (CT-12 step 5, CT-14). The worker writes the data and `parse_status` but never the file's
 * `status` (DEC-08), so on PARSED the Backend makes the file ACTIVE and the previous ACTIVE file REPLACED. On any other
 * outcome the file stays STAGED. A run failed by the Backend's stale sweep left `parse_status` PENDING, which blocks every
 * new upload of the request (P3-H1), so it becomes FAILED here (Q16).
 */
class BaplieParseCompletionHandler implements CompletionHandler
{
    public function __construct(private readonly AuditService $audit) {}

    public function handle(CompletionMessage $completion, ?RunOutcome $outcome): void
    {
        $run = BaplieParseRun::query()->findOrFail($completion->runId);
        $requestId = BaplieFile::query()->whereKey($run->baplie_file_id)->value('berthing_request_id');

        // The request first, then the file: the order of the upload and the withdraw.
        BerthingRequest::query()->lockForUpdate()->findOrFail($requestId);
        $file = BaplieFile::query()->lockForUpdate()->findOrFail($run->baplie_file_id);

        if ($outcome->failed()) {
            $this->releaseTimedOut($file, $run);

            return;
        }

        $parseOutcome = BaplieParseRunOutcome::from($outcome->outcome);

        if ($parseOutcome === BaplieParseRunOutcome::Parsed) {
            $this->activate($file);
        }

        event(new BaplieParseFinished($file->id, $file->berthing_request_id, $parseOutcome));
    }

    private function activate(BaplieFile $file): void
    {
        if ($file->status !== BaplieFileStatus::Staged) {
            Log::warning('A parsed BAPLIE file is not STAGED any more and is not activated.', [
                'baplie_file_id' => $file->id,
                'status' => $file->status->value,
            ]);

            return;
        }

        $previous = BaplieFile::query()
            ->where('berthing_request_id', $file->berthing_request_id)
            ->where('status', BaplieFileStatus::Active)
            ->lockForUpdate()
            ->first();

        // REPLACED first: a request has one ACTIVE file (`active_request_key`).
        if ($previous !== null) {
            $previous->update(['status' => BaplieFileStatus::Replaced]);
            $this->audit->recordUpdated($previous, null);
        }

        $file->update(['status' => BaplieFileStatus::Active]);
        $this->audit->recordUpdated($file, null);

        event(new BaplieFileActivated($file->id, $file->berthing_request_id, $previous?->id));
    }

    private function releaseTimedOut(BaplieFile $file, BaplieParseRun $run): void
    {
        // A worker that failed wrote FAILED itself; a newer run (a re-parse) owns the file now.
        if ($file->parse_status !== BaplieFileParseStatus::Pending || $this->hasNewerRun($run)) {
            return;
        }

        $file->forceFill(['parse_status' => BaplieFileParseStatus::Failed])->save();
        $this->audit->recordUpdated($file, null);
    }

    private function hasNewerRun(BaplieParseRun $run): bool
    {
        return BaplieParseRun::query()
            ->where('baplie_file_id', $run->baplie_file_id)
            ->where('id', '>', $run->id)
            ->exists();
    }
}
