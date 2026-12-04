<?php

namespace App\Modules\MasterData\Services;

use Illuminate\Support\Facades\DB;

/**
 * The `datum_reference` of the active tide constituent set, or null when no set is active (P2-F5). Berths and the
 * active channel must keep this datum (Coding Notes §3). The set's model lives in Environment, a later module than
 * MasterData, so the table is read with the query builder (ModuleArchitectureTest).
 */
class ActiveTideDatum
{
    public function get(): ?string
    {
        $datum = DB::table('tide_constituent_sets')->where('is_active', true)->value('datum_reference');

        return is_string($datum) ? $datum : null;
    }
}
