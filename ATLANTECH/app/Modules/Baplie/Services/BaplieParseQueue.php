<?php

namespace App\Modules\Baplie\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Enums\BaplieParseSource;
use App\Modules\AiBridge\Messages\BaplieParseMessage;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Services\AiRunDispatcher;
use App\Modules\Baplie\Enums\BaplieParseRunSource;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\RunStatus;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Queues a parse of a stored BAPLIE file (CT-12): an older parse run of the file is REPLACED, the new one is QUEUED and
 * its C-04 job is sent after commit. Every row it writes is audited (FR-GL-02).
 *
 * Two entry points: `queueUploaded()` sends the run an upload already created (P3-H1 inserts and audits it in the upload
 * transaction, CT-12); `queue()` creates a new run for a re-parse, such as a BAPLIE correction (STAGED_PAYLOAD).
 */
class BaplieParseQueue
{
    public function __construct(private readonly AiRunDispatcher $dispatcher, private readonly AuditService $audit) {}

    /**
     * For P3-H3: call it in the upload transaction, after P3-H1 created the run. It writes no run row and no audit row
     * (the upload wrote both); it only stores the C-04 job, which is pushed after commit.
     *
     * @throws LogicException Without an open transaction, or for a run that is not QUEUED (CT-08 §5 rule 3).
     */
    public function queueUploaded(BaplieParseRun $run): AiJobDispatch
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The upload run is queued in the upload transaction.');
        }

        if ($run->status !== RunStatus::Queued || $run->triggered_by === null) {
            throw new LogicException('Only a QUEUED parse run with the uploading user is sent.');
        }

        return $this->dispatcher->queue(BaplieParseMessage::make(
            $run->id,
            $run->baplie_file_id,
            BaplieParseSource::from($run->source->value),
            $run->triggered_by,
        ));
    }

    /**
     * A new parse run of a stored file, replacing any older one.
     *
     * @param  User  $actor  The uploader for `FILE`, the correcting user for `STAGED_PAYLOAD` (CT-08 §3).
     *
     * @throws LogicException Without an open transaction.
     */
    public function queue(BaplieFile $file, BaplieParseRunSource $source, User $actor): BaplieParseRun
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A run row is created in the same transaction as the change that causes it.');
        }

        BaplieFile::query()->lockForUpdate()->findOrFail($file->id);

        $older = BaplieParseRun::query()
            ->where('baplie_file_id', $file->id)
            ->whereIn('status', [RunStatus::Queued, RunStatus::Running])
            ->lockForUpdate()
            ->get();

        foreach ($older as $replaced) {
            $replaced->forceFill(['status' => RunStatus::Replaced])->save();
            $this->audit->recordUpdated($replaced, $actor->id);
        }

        $run = new BaplieParseRun(['baplie_file_id' => $file->id, 'source' => $source, 'triggered_by' => $actor->id, 'queued_at' => now()]);
        $run->forceFill(['status' => RunStatus::Queued])->save();
        $this->audit->recordCreated($run->refresh(), $actor->id);

        $this->dispatcher->queue(BaplieParseMessage::make($run->id, $file->id, BaplieParseSource::from($source->value), $actor->id));

        return $run;
    }
}
