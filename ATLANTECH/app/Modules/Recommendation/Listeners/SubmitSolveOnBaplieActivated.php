<?php

namespace App\Modules\Recommendation\Listeners;

use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\Baplie\Events\BaplieFileActivated;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Recommendation\Services\Part2TriggerInbox;
use Illuminate\Support\Facades\DB;

/**
 * The `NEW_REQUEST` solve of a container vessel whose window was confirmed before its BAPLIE became ACTIVE (CT-10 v1.2,
 * DEC-28). When the BAPLIE comes first there is nothing to do here: the window confirmation submits the trigger (P4-J3).
 *
 * It runs after the completion's commit, so a failure is reported and stops here: the completion is already handled, and the
 * listeners after this one must still run.
 */
class SubmitSolveOnBaplieActivated
{
    public function __construct(private readonly Part2TriggerInbox $inbox) {}

    public function handle(BaplieFileActivated $event): void
    {
        rescue(function () use ($event): void {
            if ($this->waitsForBaplie($event->berthingRequestId)) {
                DB::transaction(fn () => $this->inbox->submit(Part2Trigger::newRequest([$event->berthingRequestId])));
            }
        });
    }

    /**
     * A request that already has a recommendation is not solved again for a new file: staff press "Regenerate".
     */
    private function waitsForBaplie(int $requestId): bool
    {
        return BerthingRequest::query()
            ->whereKey($requestId)
            ->where('status', BerthingRequestStatus::EntryWindowConfirmed)
            ->whereRelation('vessel.vesselType', 'code', VesselType::CONTAINER)
            ->exists();
    }
}
