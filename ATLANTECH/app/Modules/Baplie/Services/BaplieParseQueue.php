<?php

namespace App\Modules\Baplie\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Enums\BaplieParseSource;
use App\Modules\AiBridge\Messages\BaplieParseMessage;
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
 * its C-04 job is sent after commit. Every row it writes is audited (FR-GL-02). For a re-parse: the upload creates its
 * own run (P3-H1), and P3-H3 sends that one with `AiRunDispatcher` (review conflict, P3-I2).
 */
class BaplieParseQueue
{
    public function __construct(private readonly AiRunDispatcher $dispatcher, private readonly AuditService $audit) {}

    /**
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
