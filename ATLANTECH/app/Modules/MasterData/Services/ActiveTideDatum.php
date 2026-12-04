<?php

namespace App\Modules\MasterData\Services;

use Illuminate\Support\Facades\DB;

/**
 * Whether the active tide constituent set has another datum than a berth or a channel (P2-F5). Berths and the active
 * channel must keep the active set's datum (Coding Notes §3). The set's model lives in Environment, a later module than
 * MasterData, so the table is read with the query builder (ModuleArchitectureTest).
 *
 * The comparison is SQL `!=`, the same as `TideConstituentSetService` uses for activation, so both sides follow the
 * column collation. The read takes a shared lock: it waits for an activation in progress and then sees the committed
 * set, and an activation cannot start until this write commits.
 */
class ActiveTideDatum
{
    public function differsFrom(string $depthDatum): bool
    {
        return DB::table('tide_constituent_sets')
            ->where('is_active', true)
            ->where('datum_reference', '!=', $depthDatum)
            ->sharedLock()
            ->exists();
    }
}
