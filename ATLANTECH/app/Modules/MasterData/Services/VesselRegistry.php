<?php

namespace App\Modules\MasterData\Services;

use App\Modules\MasterData\Models\Vessel;
use App\Modules\Shared\Audit\AuditService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;

/**
 * Find or create a vessel by IMO number (FR-BR-02; BAPLIE reuses it, P3-H3). A stored vessel is never changed here.
 */
class VesselRegistry
{
    private const array ATTRIBUTES = ['imo_number', 'name', 'vessel_type_id', 'loa', 'beam', 'max_draft', 'net_tonnage', 'moulded_depth'];

    /**
     * Not fillable because an AI worker may write them too (CT-15); on a new row the Backend sets them.
     */
    private const array SHARED_ATTRIBUTES = ['call_sign', 'flag_state'];

    public function __construct(private readonly AuditService $audit) {}

    /**
     * Runs `$write` in one transaction with the vessel of this IMO locked, creating (and auditing) the vessel first when it
     * does not exist. Writes for one vessel therefore wait for each other. Call it with no transaction of your own open.
     *
     * The order matters under MySQL REPEATABLE READ:
     *
     * - The IMO is looked up **before** the transaction. A plain read inside it would fix the snapshot before the vessel is
     *   locked, and `$write` would miss what a concurrent write for the same vessel committed.
     * - Only a row that exists is locked. `FOR UPDATE` on a missing IMO takes a gap lock that two transactions can both
     *   hold, and their inserts then deadlock.
     * - When another request created the IMO first, the whole transaction is rolled back and run again; the second run
     *   finds the committed row. The duplicate-key error leaves a shared lock on that row, and two losers upgrading it
     *   would deadlock. It runs a third time only if that other request rolled back, so the vessel is missing again.
     *
     * @template TResult
     *
     * @param  array{imo_number: string, name: string, vessel_type_id: int|string, loa: numeric, beam: numeric, max_draft: numeric, net_tonnage?: int|string|null, moulded_depth?: numeric|null, call_sign?: string|null, flag_state?: string|null}  $data
     * @param  Closure(Vessel): TResult  $write  It runs again from the start on the retry.
     * @return TResult
     */
    public function transactionWithVessel(array $data, int $actorId, Closure $write): mixed
    {
        $knownId = Vessel::query()->where('imo_number', $data['imo_number'])->value('id');
        $imoWasTaken = false;

        try {
            return $this->audit->transaction(function () use ($data, $actorId, $write, $knownId, &$imoWasTaken): mixed {
                if ($knownId !== null) {
                    return $write(Vessel::query()->lockForUpdate()->findOrFail($knownId));
                }

                $vessel = new Vessel(Arr::only($data, self::ATTRIBUTES));
                $vessel->forceFill(Arr::only($data, self::SHARED_ATTRIBUTES));

                try {
                    $vessel->save();
                } catch (UniqueConstraintViolationException $exception) {
                    $imoWasTaken = true;

                    throw $exception;
                }

                $this->audit->recordCreated($vessel, $actorId);

                return $write($vessel);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! $imoWasTaken) {
                throw $exception;
            }
        }

        // The row is committed, so the second run finds it (Q3).
        return $this->transactionWithVessel($data, $actorId, $write);
    }
}
