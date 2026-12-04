<?php

namespace App\Modules\Environment\Services;

use App\Modules\Environment\Models\TideConstituentSet;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\NavigationChannel;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Activating a tide constituent set (P2-F5, AIBD-040, DEC-38: the Marine Safety Officer on P-59). Only one set is active
 * (`active_key`), and its `datum_reference` equals the depth datum of every active navigation channel and of every
 * berth, whatever its status; otherwise the tide heights and the depths would be measured from different levels.
 * There is no deactivation without a replacement: the A2 tide computation always needs a set.
 */
class TideConstituentSetService
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * Make `$set` the only active set. Already active: a no-op (200, nothing written).
     *
     * @throws ValidationException 422 `errors.tide_sets.empty` or `errors.tide_sets.datum_mismatch`.
     * @throws ApiProblemException 409 CONFLICT when another activation won a race (`active_key`, or a deadlock).
     */
    public function activate(TideConstituentSet $set, int $actorId): TideConstituentSet
    {
        try {
            return $this->audit->transaction(function () use ($set, $actorId): TideConstituentSet {
                $rows = TideConstituentSet::query()
                    ->where(fn ($query) => $query->whereKey($set->id)->orWhere('is_active', true))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $locked = $rows->firstWhere('id', $set->id) ?? throw (new ModelNotFoundException)->setModel(TideConstituentSet::class, [$set->id]);

                if ($locked->is_active) {
                    return $locked;
                }

                $current = $rows->first(fn (TideConstituentSet $row) => $row->is_active);

                if (! $locked->tideConstituentsByConstituentSet()->exists()) {
                    throw ValidationException::withMessages(['datum_reference' => 'errors.tide_sets.empty']);
                }

                $this->assertDatumMatchesChannelAndBerths($locked->datum_reference);

                if ($current !== null) {
                    $current->is_active = false;
                    $current->save();
                    $this->audit->recordUpdated($current, $actorId);
                }

                $locked->is_active = true;
                $locked->save();
                $this->audit->recordUpdated($locked, $actorId);

                return $locked->refresh();
            });
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), 'active_key') || $exception->getCode() === '40001') {
                throw ApiProblemException::conflict('errors.conflict');
            }

            throw $exception;
        }
    }

    /**
     * Read after the set rows are locked: a berth or channel write takes a shared lock on the sets before its datum check
     * (`ActiveTideDatum`), so it either committed before this lock (and is seen here) or waits until this activation
     * commits (and then compares with the new set). No lock is taken on berths or channels, so no lock cycle is possible.
     *
     * @throws ValidationException 422 `errors.tide_sets.datum_mismatch`.
     */
    private function assertDatumMatchesChannelAndBerths(string $datum): void
    {
        $channelDiffers = NavigationChannel::query()->where('is_active', true)->where('depth_datum', '!=', $datum)->exists();
        $berthDiffers = Berth::query()->where('depth_datum', '!=', $datum)->exists();

        if ($channelDiffers || $berthDiffers) {
            throw ValidationException::withMessages(['datum_reference' => 'errors.tide_sets.datum_mismatch']);
        }
    }
}
