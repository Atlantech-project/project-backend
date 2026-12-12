<?php

namespace App\Modules\Access;

use App\Modules\Access\Console\PublishRoleMatrix;
use App\Modules\Access\Enums\Ability;
use App\Modules\Access\Http\Middleware\EnsureAbility;
use App\Modules\Access\Http\Middleware\EnsureMinAppVersion;
use App\Modules\Access\Http\Middleware\EnsureTerminalScope;
use App\Modules\Access\Models\PersonalAccessToken;
use App\Modules\Access\Models\User;
use App\Modules\Access\Services\AccessSseViewerResolver;
use App\Modules\Access\Services\RolePermissions;
use App\Modules\Realtime\Contracts\SseViewerResolver;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

/**
 * Access: users, roles, devices and terminal scope (P1, P2).
 */
class AccessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Who an SSE stream is for (P3-I4): Realtime may not use Access, so Access provides it.
        $this->app->bind(SseViewerResolver::class, AccessSseViewerResolver::class);
    }

    public function boot(Router $router): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PublishRoleMatrix::class]);
        }

        $router->aliasMiddleware('ability', EnsureAbility::class);
        $router->aliasMiddleware('terminal.scope', EnsureTerminalScope::class);
        $router->aliasMiddleware('app.version', EnsureMinAppVersion::class);

        // Mobile tokens (P1-C3): the token model with `revoked_at` and the slide; a revoked token answers 401 like an expired one.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid && ! $token->isRevoked(),
        );

        foreach (Ability::cases() as $ability) {
            Gate::define($ability->value, function (User $user) use ($ability): bool {
                $role = $user->accessScope()->role;

                return $role !== null && RolePermissions::allows($role, $ability);
            });
        }
    }
}
