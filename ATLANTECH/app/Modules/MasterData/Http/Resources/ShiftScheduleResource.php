<?php

namespace App\Modules\MasterData\Http\Resources;

use App\Modules\MasterData\Models\PilotSchedule;
use App\Modules\MasterData\Models\TerminalSupervisorSchedule;
use App\Modules\MasterData\Models\TugMasterSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One pilot, tug master (P2-F3) or yard supervisor (P5-M5) schedule entry: the person (with `is_active`, Q4), the port-local date and the shift.
 *
 * @property PilotSchedule|TugMasterSchedule|TerminalSupervisorSchedule $resource
 */
class ShiftScheduleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $schedule = $this->resource;
        $person = match (true) {
            $schedule instanceof PilotSchedule => $schedule->pilotUser->user,
            $schedule instanceof TugMasterSchedule => $schedule->tugMasterUser->user,
            default => $schedule->supervisorUser,
        };

        return [
            'id' => $schedule->id,
            'user_id' => $person->id,
            'name' => $person->name,
            'is_active' => $person->is_active,
            'shift_date' => $schedule->shift_date->toDateString(),
            'port_shift' => [
                'id' => $schedule->portShift->id,
                'code' => $schedule->portShift->code,
                'start_time' => substr($schedule->portShift->start_time, 0, 5),
                'end_time' => substr($schedule->portShift->end_time, 0, 5),
            ],
        ];
    }
}
