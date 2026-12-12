<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\AiBridge\Messages\Part1RunMessage;
use App\Modules\AiBridge\Services\AiRunDispatcher;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\RunStatus;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Queues a Part 1 run of a berthing request: the older run is REPLACED, the new one is QUEUED and its C-01 job is sent
 * after commit (CT-09, CT-15). Every row it writes is audited (FR-GL-02); the caller owns the transaction and the status change.
 */
class Part1RunQueue
{
    public function __construct(private readonly AiRunDispatcher $dispatcher, private readonly AuditService $audit) {}

    /**
     * Use it as the `$alsoInTransaction` of `BerthingRequestTransitions::transition()` or inside your own transaction.
     *
     * @throws LogicException Without an open transaction.
     */
    public function queue(BerthingRequest $request, Part1RunReason $reason, ?User $actor, ?int $manualForecastRunId = null): Part1Run
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A run row is created in the same transaction as the change that causes it.');
        }

        BerthingRequest::query()->lockForUpdate()->findOrFail($request->id);

        $older = Part1Run::query()
            ->where('berthing_request_id', $request->id)
            ->whereIn('status', [RunStatus::Queued, RunStatus::Running])
            ->lockForUpdate()
            ->get();

        foreach ($older as $replaced) {
            $replaced->forceFill(['status' => RunStatus::Replaced])->save();
            $this->audit->recordUpdated($replaced, $actor?->id);
        }

        $run = new Part1Run(['berthing_request_id' => $request->id, 'queued_at' => now()]);
        $run->forceFill(['status' => RunStatus::Queued])->save();
        $this->audit->recordCreated($run->refresh(), $actor?->id);

        $this->dispatcher->queue(Part1RunMessage::make($run->id, $request->id, $reason, $actor?->id, $manualForecastRunId));

        return $run;
    }
}
