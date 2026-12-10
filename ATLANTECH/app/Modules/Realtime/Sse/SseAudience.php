<?php

namespace App\Modules\Realtime\Sse;

use App\Modules\Realtime\Enums\SseEventType;
use LogicException;

/**
 * Who may receive one stored event: the receiver roles of its type, narrowed to a terminal when the event belongs to one,
 * or a single user (CT-05 §4).
 */
final readonly class SseAudience
{
    /**
     * @param  list<string>  $roles
     */
    private function __construct(
        public array $roles,
        public ?int $terminalId,
        public ?int $userId,
    ) {}

    /**
     * The receivers CT-05 §5 gives the type. `$terminalId` is the terminal the changed entity belongs to; null for a
     * port-wide event.
     *
     * @throws LogicException For an event addressed to one user, or for `RESYNC`.
     */
    public static function forType(SseEventType $type, ?int $terminalId): self
    {
        $roles = $type->receiverRoles();

        if ($roles === null) {
            throw new LogicException("SSE event {$type->value} has no receiver roles; use SseAudience::user() or do not store it.");
        }

        return new self($roles, $terminalId, null);
    }

    public static function user(int $userId): self
    {
        return new self([], null, $userId);
    }

    /**
     * True when the viewer may receive the event: the user it is addressed to, or a receiver role that reaches its terminal.
     * A terminal-scoped viewer gets an event of another terminal never; a port-wide viewer gets every terminal (CT-05 §4).
     */
    public function allows(SseViewer $viewer): bool
    {
        if ($this->userId !== null) {
            return $this->userId === $viewer->userId;
        }

        if ($viewer->role === null || ! in_array($viewer->role, $this->roles, true)) {
            return false;
        }

        return $this->terminalId === null
            || ! $viewer->terminalScoped
            || in_array($this->terminalId, $viewer->terminalIds, true);
    }

    /**
     * @return array{roles: list<string>, terminal_id: int|null, user_id: int|null}
     */
    public function toArray(): array
    {
        return ['roles' => $this->roles, 'terminal_id' => $this->terminalId, 'user_id' => $this->userId];
    }

    /**
     * @param  array{roles?: list<string>, terminal_id?: int|null, user_id?: int|null}  $stored
     */
    public static function fromArray(array $stored): self
    {
        return new self(
            array_values($stored['roles'] ?? []),
            isset($stored['terminal_id']) ? (int) $stored['terminal_id'] : null,
            isset($stored['user_id']) ? (int) $stored['user_id'] : null,
        );
    }
}
