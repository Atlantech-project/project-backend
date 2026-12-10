<?php

namespace App\Modules\Access\Services;

use App\Modules\Access\Enums\Ability;
use App\Modules\Access\Models\User;
use App\Modules\Realtime\Contracts\SseViewerResolver;
use App\Modules\Realtime\Sse\SseViewer;

/**
 * Builds the SSE viewer from the user's active role and terminal (P3-I4 step 5). Read fresh each time, so the stream's
 * re-check sees a deactivation, a pending password change or a role change (Q8).
 */
class AccessSseViewerResolver implements SseViewerResolver
{
    public function resolve(int $userId): ?SseViewer
    {
        $user = User::query()->find($userId);

        if ($user === null || ! $user->is_active || $user->must_change_password) {
            return null;
        }

        $scope = AccessScope::for($user);

        if ($scope->role === null || ! RolePermissions::allows($scope->role, Ability::EventsRead)) {
            return null;
        }

        return new SseViewer($user->id, $scope->role->value, $scope->isTerminalScoped(), $scope->terminalIds);
    }
}
