<?php

namespace Database\Factories\MasterData;

use App\Modules\Access\Models\User;
use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\TerminalSupervisorSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TerminalSupervisorSchedule>
 */
class TerminalSupervisorScheduleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'terminal_id' => Terminal::factory(),
            'supervisor_user_id' => User::factory(),
            'shift_date' => today(),
            'port_shift_id' => PortShift::factory(),
            'created_by' => User::factory(),
        ];
    }
}
