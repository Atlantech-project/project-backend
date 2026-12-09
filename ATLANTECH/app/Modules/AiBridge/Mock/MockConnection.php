<?php

namespace App\Modules\AiBridge\Mock;

use App\Modules\AiBridge\Enums\AiJobType;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The one place that decides which database connection a mock worker writes through. For now every queue uses the
 * default connection; whether each queue should use its own `w_*` account (P3-I5) is an open question for the lead
 * (docs/tasks/P3-I6.md Q2), and answering it changes only this class.
 */
class MockConnection
{
    public function for(AiJobType $jobType): ConnectionInterface
    {
        return DB::connection();
    }
}
