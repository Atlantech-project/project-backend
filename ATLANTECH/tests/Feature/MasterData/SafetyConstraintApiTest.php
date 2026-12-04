<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\MasterData\Enums\ConstraintTypeUnit;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\ConstraintType;
use App\Modules\MasterData\Models\SafetyConstraint;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;

/*
 * P2-F5 safety constraints (FR-MD-14, P-59): the Marine Safety Officer writes, office and terminal roles read; two
 * constraints of the same type and scope never share an instant; nothing is deleted. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->travelTo('2026-12-10 12:00:00');
    $this->mso = makeUserWithRole(Role::MarineSafetyOfficer);
    $this->type = ConstraintType::factory()->create(['unit' => ConstraintTypeUnit::Knots]);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function constraintBody(ConstraintType $type, array $overrides = []): array
{
    return [
        'constraint_type_id' => $type->id,
        'value' => 25,
        'active_from' => '2026-12-11T00:00:00Z',
        ...$overrides,
    ];
}

function constraintRow(ConstraintType $type, array $overrides = []): SafetyConstraint
{
    return SafetyConstraint::factory()->create([
        'constraint_type_id' => $type->id,
        'active_from' => '2026-12-01 00:00:00',
        'active_to' => null,
        ...$overrides,
    ])->refresh();
}

function terminalWithBerth(): array
{
    $terminal = Terminal::factory()->create(['is_active' => true]);
    $berth = Berth::factory()->create();
    $berth->terminals()->attach($terminal->id);

    return [$terminal, $berth];
}

it('creates a port-wide constraint with the actor as creator, and audits it', function () {
    $response = $this->actingAs($this->mso, 'web')->postJson('/api/v1/safety-constraints', constraintBody($this->type, ['active_from' => '2026-12-11T02:00:00+02:00']))
        ->assertCreated()
        ->assertJsonPath('terminal_id', null)
        ->assertJsonPath('value', 25)
        ->assertJsonPath('state', 'UPCOMING')
        ->assertJsonPath('constraint_type.code', $this->type->code);

    $constraint = SafetyConstraint::query()->sole();

    expect($constraint->created_by)->toBe($this->mso->id)
        ->and($constraint->active_from->format('Y-m-d H:i:s'))->toBe('2026-12-11 00:00:00')
        ->and($response->json('version'))->toBe(VersionToken::of($constraint))
        ->and(AuditLog::query()->where('action', AuditLogAction::Create)->where('entity_type', 'safety_constraints')->sole()->actor_id)->toBe($this->mso->id);
});

it('refuses an overlap of the same type and scope with 422 and no audit row', function (array $existing, array $sent) {
    constraintRow($this->type, $existing);

    $this->actingAs($this->mso, 'web')->postJson('/api/v1/safety-constraints', constraintBody($this->type, $sent))
        ->assertUnprocessable()
        ->assertJsonPath('errors.active_from.0', 'errors.safety_constraints.overlap');

    expect(SafetyConstraint::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('entity_type', 'safety_constraints')->count())->toBe(0);
})->with([
    'open vs later start' => [['active_to' => null], ['active_from' => '2027-01-01T00:00:00Z']],
    'inside a closed period' => [['active_to' => '2027-01-01 00:00:00'], ['active_from' => '2026-12-20T00:00:00Z', 'active_to' => '2026-12-21T00:00:00Z']],
    'new open period covers an old one' => [['active_from' => '2027-02-01 00:00:00', 'active_to' => '2027-03-01 00:00:00'], ['active_from' => '2027-01-01T00:00:00Z']],
]);

it('accepts touching periods, another scope and another type', function () {
    [$terminal, $berth] = terminalWithBerth();
    $tanker = VesselType::factory()->create();
    constraintRow($this->type, ['active_to' => '2027-01-01 00:00:00']);
    constraintRow($this->type, ['terminal_id' => $terminal->id, 'berth_id' => $berth->id]);

    $this->actingAs($this->mso, 'web');
    $this->postJson('/api/v1/safety-constraints', constraintBody($this->type, ['active_from' => '2027-01-01T00:00:00Z']))->assertCreated();
    $this->postJson('/api/v1/safety-constraints', constraintBody($this->type, ['terminal_id' => $terminal->id]))->assertCreated();
    $this->postJson('/api/v1/safety-constraints', constraintBody($this->type, ['terminal_id' => $terminal->id, 'berth_id' => $berth->id, 'vessel_type_id' => $tanker->id]))->assertCreated();
    $this->postJson('/api/v1/safety-constraints', constraintBody(ConstraintType::factory()->create()))->assertCreated();

    expect(SafetyConstraint::query()->count())->toBe(6);
});

it('refuses a berth without one of its terminals, and an inactive terminal', function () {
    [$terminal, $berth] = terminalWithBerth();
    $otherTerminal = Terminal::factory()->create(['is_active' => true]);
    $inactive = Terminal::factory()->create(['is_active' => false]);

    $this->actingAs($this->mso, 'web');
    $this->postJson('/api/v1/safety-constraints', constraintBody($this->type, ['berth_id' => $berth->id]))
        ->assertUnprocessable()->assertJsonPath('errors.terminal_id.0', 'errors.safety_constraints.terminal_required');
    $this->postJson('/api/v1/safety-constraints', constraintBody($this->type, ['berth_id' => $berth->id, 'terminal_id' => $otherTerminal->id]))
        ->assertUnprocessable()->assertJsonPath('errors.berth_id.0', 'errors.safety_constraints.berth_terminal_mismatch');
    $this->postJson('/api/v1/safety-constraints', constraintBody($this->type, ['terminal_id' => $inactive->id]))
        ->assertUnprocessable()->assertJsonPath('errors.terminal_id.0', 'errors.safety_constraints.terminal_inactive');
});

it('validates the period, the value range of the unit and the fixed fields', function (array $body, string $field) {
    $percent = ConstraintType::factory()->create(['unit' => ConstraintTypeUnit::Percent]);
    $body = array_map(fn ($value) => $value === 'PERCENT_TYPE' ? $percent->id : $value, $body);

    $this->actingAs($this->mso, 'web')->postJson('/api/v1/safety-constraints', constraintBody($this->type, $body))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'end before start' => [['active_to' => '2026-12-10T00:00:00Z'], 'active_to'],
    'naive time' => [['active_from' => '2026-12-11T00:00:00'], 'active_from'],
    'negative value' => [['value' => -1], 'value'],
    'four decimals' => [['value' => 1.2345], 'value'],
    'percent above 100' => [['constraint_type_id' => 'PERCENT_TYPE', 'value' => 101], 'value'],
    'creator sent' => [['created_by' => 1], 'created_by'],
    'unknown imdg class' => [['imdg_class' => 'ZZ'], 'imdg_class'],
]);

it('edits every field but the type of an UPCOMING constraint, and audits before and after', function () {
    $constraint = constraintRow($this->type, ['active_from' => '2026-12-20 00:00:00', 'value' => 25]);

    $this->actingAs($this->mso, 'web')->putJson("/api/v1/safety-constraints/{$constraint->id}", [
        'value' => 20,
        'active_from' => '2026-12-21T00:00:00Z',
        'version' => VersionToken::of($constraint),
    ])->assertOk()->assertJsonPath('value', 20);

    $audit = AuditLog::query()->where('action', AuditLogAction::Update)->where('entity_type', 'safety_constraints')->sole();

    expect((float) $audit->before_state['value'])->toBe(25.0)
        ->and((float) $audit->after_state['value'])->toBe(20.0);

    $this->putJson("/api/v1/safety-constraints/{$constraint->id}", ['constraint_type_id' => $this->type->id, 'version' => VersionToken::of($constraint->fresh())])
        ->assertUnprocessable()->assertJsonValidationErrors('constraint_type_id');
});

it('lets an ACTIVE constraint change only its end, not into the past', function () {
    $constraint = constraintRow($this->type);

    $this->actingAs($this->mso, 'web');
    $this->putJson("/api/v1/safety-constraints/{$constraint->id}", ['value' => 30, 'version' => VersionToken::of($constraint)])
        ->assertUnprocessable()->assertJsonPath('errors.active_from.0', 'errors.safety_constraints.active_fields_only');
    $this->putJson("/api/v1/safety-constraints/{$constraint->id}", ['active_to' => '2026-12-09T00:00:00Z', 'version' => VersionToken::of($constraint)])
        ->assertUnprocessable()->assertJsonPath('errors.active_to.0', 'errors.safety_constraints.end_in_past');
    $this->putJson("/api/v1/safety-constraints/{$constraint->id}", ['active_to' => '2027-01-01T00:00:00Z', 'version' => VersionToken::of($constraint)])
        ->assertOk()->assertJsonPath('state', 'ACTIVE');
});

it('closes an ACTIVE constraint now or at a given time, and refuses closing an UPCOMING one with 409', function () {
    $active = constraintRow($this->type);
    $upcoming = constraintRow(ConstraintType::factory()->create(), ['active_from' => '2026-12-20 00:00:00']);

    $this->actingAs($this->mso, 'web');
    $this->postJson("/api/v1/safety-constraints/{$active->id}/close", ['version' => VersionToken::of($active)])
        ->assertOk()->assertJsonPath('state', 'EXPIRED');
    expect($active->fresh()->active_to->format('Y-m-d H:i:s'))->toBe('2026-12-10 12:00:00');

    $this->postJson("/api/v1/safety-constraints/{$upcoming->id}/close", ['version' => VersionToken::of($upcoming)])
        ->assertConflict()->assertJsonPath('code', 'CONFLICT');
    expect(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->where('entity_type', 'safety_constraints')->sole()->entity_id)->toBe($upcoming->id);
});

it('closes a constraint in its first second one second after its start', function () {
    $constraint = constraintRow($this->type, ['active_from' => '2026-12-10 12:00:00']);
    $this->travelTo('2026-12-10 12:00:00.400');

    $this->actingAs($this->mso, 'web')->postJson("/api/v1/safety-constraints/{$constraint->id}/close", ['version' => VersionToken::of($constraint)])
        ->assertOk();

    expect($constraint->fresh()->active_to->format('Y-m-d H:i:s'))->toBe('2026-12-10 12:00:01');
});

it('refuses a close that would move the end later', function () {
    $constraint = constraintRow($this->type, ['active_to' => '2026-12-20 00:00:00']);

    $this->actingAs($this->mso, 'web')->postJson("/api/v1/safety-constraints/{$constraint->id}/close", ['active_to' => '2026-12-25T00:00:00Z', 'version' => VersionToken::of($constraint)])
        ->assertUnprocessable()->assertJsonPath('errors.active_to.0', 'errors.safety_constraints.close_extends');

    expect($constraint->fresh()->active_to->format('Y-m-d'))->toBe('2026-12-20');
});

it('refuses any change to an EXPIRED constraint with 409, audited', function () {
    $expired = constraintRow($this->type, ['active_to' => '2026-12-05 00:00:00']);

    $this->actingAs($this->mso, 'web')->putJson("/api/v1/safety-constraints/{$expired->id}", ['active_to' => '2027-01-01T00:00:00Z', 'version' => VersionToken::of($expired)])
        ->assertConflict()->assertJsonPath('code', 'CONFLICT');

    expect($expired->fresh()->active_to->format('Y-m-d'))->toBe('2026-12-05')
        ->and(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->where('entity_type', 'safety_constraints')->count())->toBe(1);
});

it('re-checks the overlap on update, leaving the row itself out', function () {
    $first = constraintRow($this->type, ['active_from' => '2026-12-20 00:00:00', 'active_to' => '2026-12-25 00:00:00']);
    constraintRow($this->type, ['active_from' => '2026-12-25 00:00:00', 'active_to' => null]);

    $this->actingAs($this->mso, 'web');
    $this->putJson("/api/v1/safety-constraints/{$first->id}", ['active_from' => '2026-12-21T00:00:00Z', 'version' => VersionToken::of($first)])->assertOk();
    $this->putJson("/api/v1/safety-constraints/{$first->id}", ['active_to' => '2026-12-26T00:00:00Z', 'version' => VersionToken::of($first->fresh())])
        ->assertUnprocessable()->assertJsonPath('errors.active_from.0', 'errors.safety_constraints.overlap');
});

it('refuses a stale version with 409 VERSION_CONFLICT', function () {
    $constraint = constraintRow($this->type, ['active_from' => '2026-12-20 00:00:00']);

    $this->actingAs($this->mso, 'web')->putJson("/api/v1/safety-constraints/{$constraint->id}", ['value' => 10, 'version' => '2020-01-01T00:00:00.000000Z'])
        ->assertConflict()->assertJsonPath('code', 'VERSION_CONFLICT');
});

it('lists by state and type, and shows one with its type', function () {
    $active = constraintRow($this->type);
    $upcoming = constraintRow(ConstraintType::factory()->create(), ['active_from' => '2026-12-20 00:00:00']);
    $expired = constraintRow(ConstraintType::factory()->create(), ['active_to' => '2026-12-05 00:00:00']);
    $staff = makeUserWithRole(Role::PortStaff);

    $this->actingAs($staff, 'web');
    expect($this->getJson('/api/v1/safety-constraints?state=ACTIVE')->assertOk()->json('data.*.id'))->toBe([$active->id])
        ->and($this->getJson('/api/v1/safety-constraints?state=UPCOMING')->json('data.*.id'))->toBe([$upcoming->id])
        ->and($this->getJson('/api/v1/safety-constraints?state=EXPIRED')->json('data.*.id'))->toBe([$expired->id])
        ->and($this->getJson("/api/v1/safety-constraints?constraint_type_id={$this->type->id}")->json('data.*.id'))->toBe([$active->id]);

    $this->getJson("/api/v1/safety-constraints/{$active->id}")->assertOk()->assertJsonPath('constraint_type.id', $this->type->id);
    $this->getJson('/api/v1/constraint-types')->assertOk()->assertJsonPath('meta.total', ConstraintType::query()->count());
});

it('shows a terminal-scoped reader the port-wide constraints and their own terminal only', function () {
    [$own] = terminalWithBerth();
    $other = Terminal::factory()->create(['is_active' => true]);
    $portWide = constraintRow($this->type);
    $ownRow = constraintRow($this->type, ['terminal_id' => $own->id]);
    $otherRow = constraintRow($this->type, ['terminal_id' => $other->id]);
    $reader = makeUserWithRole(Role::TerminalOfficer, unit: OrganizationUnit::factory()->create(['terminal_id' => $own->id]));

    $this->actingAs($reader, 'web');
    expect($this->getJson('/api/v1/safety-constraints')->assertOk()->json('data.*.id'))->toEqualCanonicalizing([$portWide->id, $ownRow->id]);
    $this->getJson("/api/v1/safety-constraints/{$otherRow->id}")->assertForbidden();
    $this->getJson("/api/v1/safety-constraints?terminal_id={$other->id}")->assertForbidden();
});

it('lets only the Marine Safety Officer write', function (Role $role) {
    $constraint = constraintRow($this->type, ['active_from' => '2026-12-20 00:00:00']);

    $this->actingAs(makeUserWithRole($role), 'web');
    $this->postJson('/api/v1/safety-constraints', constraintBody($this->type, ['active_from' => '2027-06-01T00:00:00Z']))->assertForbidden();
    $this->putJson("/api/v1/safety-constraints/{$constraint->id}", ['value' => 1, 'version' => VersionToken::of($constraint)])->assertForbidden();
    $this->postJson("/api/v1/safety-constraints/{$constraint->id}/close", ['version' => VersionToken::of($constraint)])->assertForbidden();
})->with([Role::PortGm, Role::PortStaff, Role::TerminalAdmin]);

it('tells P-59 which types have a port-wide constraint in force now', function () {
    $covered = ConstraintType::factory()->create(['code' => 'AAA_COVERED']);
    $onlyBerth = ConstraintType::factory()->create(['code' => 'AAA_ONLY_BERTH']);
    $onlyExpired = ConstraintType::factory()->create(['code' => 'AAA_ONLY_EXPIRED']);
    [$terminal, $berth] = terminalWithBerth();
    constraintRow($covered);
    constraintRow($onlyBerth, ['terminal_id' => $terminal->id, 'berth_id' => $berth->id]);
    constraintRow($onlyExpired, ['active_to' => '2026-12-05 00:00:00']);

    $flags = collect($this->actingAs($this->mso, 'web')->getJson('/api/v1/constraint-types?per_page=100')->assertOk()->json('data'))
        ->pluck('has_active_port_wide', 'code');

    expect($flags['AAA_COVERED'])->toBeTrue()
        ->and($flags['AAA_ONLY_BERTH'])->toBeFalse()
        ->and($flags['AAA_ONLY_EXPIRED'])->toBeFalse()
        ->and($flags[$this->type->code])->toBeFalse();
});

it('has no delete route', function () {
    $constraint = constraintRow($this->type);

    $this->actingAs($this->mso, 'web')->deleteJson("/api/v1/safety-constraints/{$constraint->id}")->assertStatus(405);
});
