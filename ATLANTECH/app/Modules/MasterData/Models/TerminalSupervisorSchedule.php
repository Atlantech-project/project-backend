<?php

namespace App\Modules\MasterData\Models;

use App\Modules\Access\Models\User;
use Database\Factories\MasterData\TerminalSupervisorScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which yard supervisor of a terminal works which fixed shift on which day (P5-M5). Supervisors have no profile table, so the
 * row points at the user.
 */
#[Table(name: 'terminal_supervisor_schedules', timestamps: false)]
#[Fillable(['terminal_id', 'supervisor_user_id', 'shift_date', 'port_shift_id', 'created_by'])]
#[UseFactory(TerminalSupervisorScheduleFactory::class)]
class TerminalSupervisorSchedule extends Model
{
    /** @use HasFactory<TerminalSupervisorScheduleFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<PortShift, $this>
     */
    public function portShift(): BelongsTo
    {
        return $this->belongsTo(PortShift::class, 'port_shift_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function supervisorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_user_id');
    }

    /**
     * @return BelongsTo<Terminal, $this>
     */
    public function terminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class, 'terminal_id');
    }
}
