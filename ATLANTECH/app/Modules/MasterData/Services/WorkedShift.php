<?php

namespace App\Modules\MasterData\Services;

use App\Modules\MasterData\Models\PortShift;

/**
 * One port shift on one day (P5-M5): the shift, the port-local date it starts on, and its real UTC interval.
 */
final readonly class WorkedShift
{
    public function __construct(
        public PortShift $shift,
        public string $date,
        public ShiftInterval $interval,
    ) {}
}
