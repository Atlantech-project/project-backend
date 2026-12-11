<?php

namespace App\Modules\Realtime\Sse;

/**
 * The signed-in user an open stream filters for: the active role (its SQL value) and, for a terminal-scoped role, the
 * terminals it reaches. Built by the `SseViewerResolver` that `Access` binds.
 */
final readonly class SseViewer
{
    /**
     * @param  list<int>  $terminalIds
     */
    public function __construct(
        public int $userId,
        public ?string $role,
        public bool $terminalScoped,
        public array $terminalIds,
    ) {}

    /**
     * True when a later read still gives the same role and terminals, so the open stream may go on (Q8).
     */
    public function sameScopeAs(self $other): bool
    {
        return $this->userId === $other->userId
            && $this->role === $other->role
            && $this->terminalScoped === $other->terminalScoped
            && $this->terminalIds === $other->terminalIds;
    }
}
