<?php

namespace App\Modules\Dispatch\Services;

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may be put on the yard work of a terminal (P5-M4): an active user whose active role is `TERMINAL_SUPERVISOR` of that
 * terminal.
 */
class TerminalSupervisors
{
    /**
     * @return Builder<User>
     */
    public function of(int $terminalId): Builder
    {
        return User::query()->where('is_active', true)
            ->whereHas('activeRoleAssignment', fn (Builder $assignment) => $assignment
                ->where('role', Role::TerminalSupervisor)
                ->whereHas('organizationUnit', fn (Builder $unit) => $unit->where('terminal_id', $terminalId)));
    }

    /**
     * The same rule for a user already read, with `activeRoleAssignment.organizationUnit` loaded for a list.
     */
    public function includes(User $user, int $terminalId): bool
    {
        $assignment = $user->activeRoleAssignment;

        return $user->is_active
            && $assignment?->role === Role::TerminalSupervisor
            && (int) $assignment->organizationUnit->terminal_id === $terminalId;
    }
}
