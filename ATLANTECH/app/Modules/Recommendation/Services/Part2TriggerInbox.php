<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Enums\SolverRunTriggerType;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\SolverRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * The one way to ask for a Part 2 solve (CT-10 "One solve at a time"). A trigger is stored in the transaction of the change
 * that causes it, and sent after the commit with every other held trigger, or later while another solve is QUEUED or RUNNING.
 *
 * It never sends inside the caller's transaction: the caller holds a request and would wait for `solver_runs`, while the
 * completion router holds the run and waits for the request, which is a deadlock (P4-K1 F1).
 */
class Part2TriggerInbox
{
    private const int DEADLOCK_ATTEMPTS = 3;

    public function __construct(private readonly SolverRunQueue $queue) {}

    /**
     * @throws LogicException Without an open transaction.
     */
    public function submit(Part2Trigger $trigger): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A Part 2 trigger is stored in the same transaction as the change that causes it.');
        }

        Part2HeldTrigger::fromTrigger($trigger)->save();

        $this->sendHeldAfterCommit();
    }

    /**
     * A failure is reported and never reaches the caller: its change is already committed, and the triggers stay held for the
     * scheduled `ai:send-held-triggers`.
     */
    public function sendHeldAfterCommit(): void
    {
        DB::afterCommit(function (): void {
            rescue(fn (): ?SolverRun => $this->sendHeld());
        });
    }

    /**
     * Send every held trigger as one solve.
     *
     * @return ?SolverRun Null when nothing is held, a solve is active, or no held request may be sent any more.
     */
    public function sendHeld(): ?SolverRun
    {
        if (Part2HeldTrigger::query()->doesntExist()) {
            return null;
        }

        return DB::transaction(function (): ?SolverRun {
            // First in the transaction: the plain reads below must see what was committed while this waited.
            if (! $this->queue->lockIfIdle()) {
                return null;
            }

            $held = Part2HeldTrigger::query()->orderBy('id')->get();
            $triggers = $this->sendable($held);
            $run = $triggers === [] ? null : $this->queue->queue($triggers, now(), $this->horizonEnd($triggers));

            // One by primary key: a range delete would lock the gap where `submit()` inserts.
            $held->each(fn (Part2HeldTrigger $trigger) => $trigger->delete());

            return $run;
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * The held triggers with only the requests a solve may still change. A trigger can go stale while it waits: the plan may
     * be confirmed, or the window reopened.
     *
     * @param  Collection<int, Part2HeldTrigger>  $held
     * @return list<Part2Trigger>
     */
    private function sendable(Collection $held): array
    {
        $requestIds = $held->flatMap(fn (Part2HeldTrigger $trigger): array => $trigger->berthing_request_ids)->unique();
        $requests = BerthingRequest::query()->with('vessel.vesselType')->findMany($requestIds)->keyBy('id');
        $withBaplie = BaplieFile::query()
            ->whereIn('berthing_request_id', $requestIds)
            ->where('status', BaplieFileStatus::Active)
            ->pluck('berthing_request_id');

        $triggers = [];

        foreach ($held as $trigger) {
            [$kept, $dropped] = collect($trigger->berthing_request_ids)->partition(
                fn (int $id): bool => $requests->has($id) && $this->maySend($trigger->trigger_type, $requests[$id], $withBaplie->contains($id)),
            );

            if ($dropped->isNotEmpty()) {
                Log::info('Requests of a held Part 2 trigger were dropped: a solve may not change them now.', [
                    'trigger_type' => $trigger->trigger_type->value,
                    'requests' => $dropped->mapWithKeys(fn (int $id): array => [$id => $requests->get($id)?->status->value])->all(),
                ]);
            }

            if ($kept->isNotEmpty()) {
                $triggers[] = $trigger->toTrigger($kept->values()->all());
            }
        }

        return $triggers;
    }

    /**
     * Which requests each trigger type may name (CT-10 "Trigger entries"). A container vessel dropped here for its missing
     * BAPLIE is submitted again when the file becomes ACTIVE.
     */
    private function maySend(SolverRunTriggerType $type, BerthingRequest $request, bool $hasActiveBaplie): bool
    {
        if ($type === SolverRunTriggerType::Replan) {
            return $request->status === BerthingRequestStatus::PlanConfirmed;
        }

        if (! in_array($request->status, [BerthingRequestStatus::EntryWindowConfirmed, BerthingRequestStatus::RecommendationGenerated], true)) {
            return false;
        }

        return $type !== SolverRunTriggerType::NewRequest
            || $hasActiveBaplie
            || $request->vessel->vesselType->code !== VesselType::CONTAINER;
    }

    /**
     * The last confirmed entry window of the requests, or now when it is past, plus the buffer.
     *
     * @param  non-empty-list<Part2Trigger>  $triggers
     */
    private function horizonEnd(array $triggers): CarbonImmutable
    {
        $lastWindowEnd = EntryWindowProposal::query()
            ->join('feasible_windows', 'feasible_windows.id', '=', 'entry_window_proposals.confirmed_window_id')
            ->whereIn('entry_window_proposals.berthing_request_id', collect($triggers)->flatMap->berthingRequestIds)
            ->where('entry_window_proposals.status', EntryWindowProposalStatus::Confirmed)
            ->max('feasible_windows.window_end');

        return CarbonImmutable::parse($lastWindowEnd ?? now())
            ->max(now())
            ->addDays((int) config('ai.part2_horizon_buffer_days'));
    }
}
