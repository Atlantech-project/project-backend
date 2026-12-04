<?php

namespace App\Modules\MasterData\Services;

use App\Modules\Access\Models\User;
use App\Modules\MasterData\Enums\SafetyConstraintState;
use App\Modules\MasterData\Models\BerthTerminal;
use App\Modules\MasterData\Models\ConstraintType;
use App\Modules\MasterData\Models\SafetyConstraint;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use App\Modules\Shared\Support\PeriodOverlap;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Creating, editing and closing safety constraints (P2-F5, FR-MD-14). Two constraints of the same type and the same
 * scope (the five scope columns, null included) never share an instant; when several scopes apply, the strictest wins
 * on read (AI-044). Nothing is deleted (FR-GL-03): an ACTIVE constraint is closed, an UPCOMING one is edited, an
 * EXPIRED one is history and stays as it was.
 */
class SafetyConstraintService
{
    private const array SCOPE = ['terminal_id', 'berth_id', 'vessel_type_id', 'imdg_class', 'equipment_category_id'];

    private const array ATTRIBUTES = [...self::SCOPE, 'value', 'active_from', 'active_to'];

    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException 422: overlap, berth not in the terminal, inactive terminal.
     */
    public function create(array $data, int $actorId): SafetyConstraint
    {
        return $this->audit->transaction(function () use ($data, $actorId): SafetyConstraint {
            $this->lockType((int) $data['constraint_type_id']);

            $constraint = new SafetyConstraint([
                ...$this->attributes($data),
                'constraint_type_id' => (int) $data['constraint_type_id'],
                'created_by' => $actorId,
            ]);
            $this->assertScope($constraint);
            $this->assertNoOverlap($constraint);

            $constraint->save();
            $constraint->refresh();
            $this->audit->recordCreated($constraint, $actorId);

            return $constraint;
        });
    }

    /**
     * UPCOMING: every field but the type; ACTIVE: only `active_to`, not before now; EXPIRED: nothing (409).
     *
     * @param  array<string, mixed>  $data
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ApiProblemException 409 CONFLICT for an EXPIRED constraint.
     * @throws ValidationException 422.
     */
    public function update(SafetyConstraint $constraint, array $data, string $version, User $actor, string $route): SafetyConstraint
    {
        return $this->write($constraint, $version, $actor, $route, function (SafetyConstraint $locked, SafetyConstraintState $state) use ($data): void {
            if ($state === SafetyConstraintState::Active && array_diff(array_keys($data), ['active_to']) !== []) {
                throw ValidationException::withMessages(['active_from' => 'errors.safety_constraints.active_fields_only']);
            }

            $locked->fill($this->attributes($data));
        });
    }

    /**
     * End an ACTIVE constraint at `active_to` (now when null), not before now and not after its current end (to move the
     * end later, edit it). Closed in its first second, it ends one second after it started. UPCOMING or EXPIRED: 409.
     *
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ApiProblemException 409 CONFLICT when the constraint is not in force.
     * @throws ValidationException 422.
     */
    public function close(SafetyConstraint $constraint, ?string $activeTo, string $version, User $actor, string $route): SafetyConstraint
    {
        return $this->write($constraint, $version, $actor, $route, function (SafetyConstraint $locked, SafetyConstraintState $state) use ($activeTo): ?string {
            if ($state === SafetyConstraintState::Upcoming) {
                return 'not_in_force';
            }

            $end = $activeTo === null ? now()->startOfSecond() : ZonedDateTime::toUtc($activeTo)->startOfSecond();

            if ($locked->active_to !== null && $end->gt($locked->active_to)) {
                throw ValidationException::withMessages(['active_to' => 'errors.safety_constraints.close_extends']);
            }

            $locked->active_to = $activeTo === null ? $end->max($locked->active_from->copy()->addSecond()) : $end;

            return null;
        });
    }

    /**
     * The shared path of update and close: type lock, version lock, state, change, checks, save, audit. A 409 is
     * returned from the transaction as a reason and refused after it, with its audit row (as `BerthService`).
     *
     * @param  callable(SafetyConstraint, SafetyConstraintState): (string|null|void)  $change
     */
    private function write(SafetyConstraint $constraint, string $version, User $actor, string $route, callable $change): SafetyConstraint
    {
        $outcome = $this->audit->transaction(function () use ($constraint, $version, $actor, $change): SafetyConstraint|string {
            $this->lockType($constraint->constraint_type_id);
            $locked = VersionToken::lockAndAssert($constraint, $version);
            $state = SafetyConstraintState::of($locked->active_from, $locked->active_to, now());

            if ($state === SafetyConstraintState::Expired) {
                return 'closed';
            }

            $reason = $change($locked, $state);

            if (is_string($reason)) {
                return $reason;
            }

            if ($state === SafetyConstraintState::Active && $locked->isDirty('active_to') && $locked->active_to !== null && $locked->active_to->lt(now()->startOfSecond())) {
                throw ValidationException::withMessages(['active_to' => 'errors.safety_constraints.end_in_past']);
            }

            if ($locked->isDirty(self::SCOPE)) {
                $this->assertScope($locked);
            }

            if ($locked->isDirty([...self::SCOPE, 'active_from', 'active_to'])) {
                $this->assertNoOverlap($locked);
            }

            $locked->save();
            $this->audit->recordUpdated($locked, $actor->id);

            return $locked->refresh();
        });

        if (is_string($outcome)) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, $outcome, $actor->id, $actor->username, 'safety_constraints', $constraint->id);

            throw ApiProblemException::conflict('errors.safety_constraints.'.$outcome);
        }

        return $outcome;
    }

    /**
     * Every write of one type waits here, so two requests cannot both pass the overlap check.
     */
    private function lockType(int $typeId): void
    {
        ConstraintType::query()->whereKey($typeId)->lockForUpdate()->firstOrFail();
    }

    /**
     * The period's instants are cut to whole seconds, as the DATETIME columns store them (MySQL would round).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attributes = Arr::only($data, self::ATTRIBUTES);

        foreach (['active_from', 'active_to'] as $field) {
            if (isset($attributes[$field])) {
                $attributes[$field] = ZonedDateTime::toUtc($attributes[$field])->startOfSecond();
            }
        }

        return $attributes;
    }

    /**
     * A berth needs one of its own terminals (`fk_sc_berth_terminal`); a terminal must be active (Q8).
     *
     * @throws ValidationException
     */
    private function assertScope(SafetyConstraint $constraint): void
    {
        if ($constraint->berth_id !== null && $constraint->terminal_id === null) {
            throw ValidationException::withMessages(['terminal_id' => 'errors.safety_constraints.terminal_required']);
        }

        if ($constraint->berth_id !== null) {
            $linked = BerthTerminal::query()
                ->where('berth_id', $constraint->berth_id)
                ->where('terminal_id', $constraint->terminal_id)
                ->exists();

            if (! $linked) {
                throw ValidationException::withMessages(['berth_id' => 'errors.safety_constraints.berth_terminal_mismatch']);
            }
        }

        if ($constraint->terminal_id !== null && $constraint->isDirty('terminal_id') && ! Terminal::query()->whereKey($constraint->terminal_id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['terminal_id' => 'errors.safety_constraints.terminal_inactive']);
        }
    }

    /**
     * Same type and same scope (a null scope column matches only null), periods `[from, to)` (SHARED-01).
     *
     * @throws ValidationException 422 `errors.safety_constraints.overlap`; `.period_invalid` when the end is not after the start.
     */
    private function assertNoOverlap(SafetyConstraint $constraint): void
    {
        if ($constraint->active_to !== null && $constraint->active_to->lte($constraint->active_from)) {
            throw ValidationException::withMessages(['active_to' => 'errors.safety_constraints.period_invalid']);
        }

        $sameScope = SafetyConstraint::query()
            ->where('constraint_type_id', $constraint->constraint_type_id)
            ->when($constraint->exists, fn ($query) => $query->whereKeyNot($constraint->id));

        foreach (self::SCOPE as $column) {
            $sameScope->where($column, $constraint->{$column});
        }

        foreach ($sameScope->get() as $other) {
            if (PeriodOverlap::instants($constraint->active_from, $constraint->active_to, $other->active_from, $other->active_to)) {
                throw ValidationException::withMessages(['active_from' => 'errors.safety_constraints.overlap']);
            }
        }
    }
}
