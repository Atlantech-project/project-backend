<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Models\User;
use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Models\TerminalSupervisorSchedule;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Events\ResourceChanged;
use App\Modules\Shared\Models\AuditLog;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

/*
 * P5-M5: the shifts of a terminal's yard supervisors. The batch rules are those of the pilots (`ShiftScheduleTest`); here also the
 * terminal, and the rule that a shift with yard work keeps a supervisor. The clock is 01:30 on 2 March in Cairo, still 1 March in UTC.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    usePortProfile('Africa/Cairo');
    $this->travelTo(CarbonImmutable::parse('2027-03-01 23:30:00', 'UTC'));
    PortShift::query()->update(['is_active' => false]);
    $this->night = PortShift::factory()->create(['code' => 'N', 'start_time' => '00:00:00', 'end_time' => '08:00:00']);
    $this->day = PortShift::factory()->create(['code' => 'D', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);

    $this->unit = OrganizationUnit::factory()->create();
    $this->admin = makeUserWithRole(Role::TerminalAdmin, unit: $this->unit);
    $this->ali = makeUserWithRole(Role::TerminalSupervisor, ['name' => 'Ali'], $this->unit);
    $this->samir = makeUserWithRole(Role::TerminalSupervisor, ['name' => 'Samir'], $this->unit);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function roster(string $method, string $path = '', array $body = [], ?User $user = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user ?? test()->admin, 'web')->json($method, '/api/v1/terminals/'.test()->unit->terminal_id."/supervisor-schedules{$path}", $body);
}

function rosterEntry(User $supervisor, PortShift $shift, string $date = '2027-03-02'): TerminalSupervisorSchedule
{
    return TerminalSupervisorSchedule::factory()->create([
        'terminal_id' => test()->unit->terminal_id, 'supervisor_user_id' => $supervisor->id, 'shift_date' => $date,
        'port_shift_id' => $shift->id, 'created_by' => test()->admin->id,
    ]);
}

it('saves a batch for the terminal, audits each entry, lists them by day and shift, and tells the AI nothing', function () {
    Event::fake([ResourceChanged::class]);
    $entry = fn (User $user, PortShift $shift, string $date): array => ['user_id' => $user->id, 'shift_date' => $date, 'port_shift_id' => $shift->id];

    roster('POST', body: ['entries' => [$entry($this->ali, $this->day, '2027-03-02'), $entry($this->samir, $this->night, '2027-03-02'), $entry($this->ali, $this->night, '2027-03-03')]])
        ->assertCreated()->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.user_id', $this->ali->id)->assertJsonPath('data.0.name', 'Ali')->assertJsonPath('data.0.port_shift.start_time', '08:00');

    expect(TerminalSupervisorSchedule::query()->distinct()->pluck('terminal_id')->all())->toBe([$this->unit->terminal_id])
        ->and(TerminalSupervisorSchedule::query()->distinct()->pluck('created_by')->all())->toBe([$this->admin->id])
        ->and(AuditLog::query()->where('action', 'CREATE')->where('entity_type', 'terminal_supervisor_schedules')->count())->toBe(3)
        ->and(roster('GET', '?from=2027-03-02&to=2027-03-02')->assertOk()->json('data.*.name'))->toBe(['Samir', 'Ali'])
        ->and(roster('GET', "?from=2027-03-01&to=2027-03-09&user_id={$this->ali->id}&port_shift_id={$this->night->id}")->json('data.*.shift_date'))->toBe(['2027-03-03']);
    Event::assertNotDispatched(ResourceChanged::class);
});

it('refuses the whole batch for an entry that breaks a rule', function (Closure $bad, string $field, string $key) {
    $good = ['user_id' => $this->samir->id, 'shift_date' => '2027-03-05', 'port_shift_id' => $this->day->id];

    $response = roster('POST', body: ['entries' => [$good, [...$good, 'user_id' => $this->ali->id, ...$bad()]]])->assertStatus(422);

    expect($response->json('errors')["entries.1.{$field}"])->toBe([$key])
        ->and(TerminalSupervisorSchedule::query()->where('shift_date', '2027-03-05')->where('supervisor_user_id', $this->samir->id)->exists())->toBeFalse();
})->with([
    'yesterday in port time' => [fn () => ['shift_date' => '2027-03-01'], 'shift_date', 'errors.schedules.past_date'],
    'supervisor of another terminal' => [fn () => ['user_id' => makeUserWithRole(Role::TerminalSupervisor)->id], 'user_id', 'errors.schedules.person_unavailable'],
    'another role of this terminal' => [fn () => ['user_id' => test()->admin->id], 'user_id', 'errors.schedules.person_unavailable'],
    'inactive supervisor' => [fn () => tap(['user_id' => test()->ali->id], fn () => test()->ali->update(['is_active' => false])), 'user_id', 'errors.schedules.person_unavailable'],
    'user without a role' => [fn () => ['user_id' => makeUserWithRole(null)->id], 'user_id', 'errors.schedules.person_unavailable'],
    'unknown user' => [fn () => ['user_id' => 999_999], 'user_id', 'validation.exists'],
    'inactive shift' => [fn () => ['port_shift_id' => PortShift::factory()->create(['is_active' => false])->id], 'port_shift_id', 'errors.schedules.shift_inactive'],
    'already there' => [fn () => tap([], fn () => rosterEntry(test()->ali, test()->day, '2027-03-05')), 'shift_date', 'errors.schedules.duplicate'],
]);

it('keeps the last supervisor of a shift with yard work', function () {
    // The ship stays from 08:00 on 2 March to 04:00 on 3 March in Cairo.
    confirmedYardPlan($this->unit->terminal_id);
    $only = rosterEntry($this->ali, $this->day);

    roster('DELETE', "/{$only->id}")->assertStatus(409)->assertJsonPath('message_key', 'errors.schedules.last_supervisor');
    $refusal = AuditLog::query()->where('action', 'REJECTED_ATTEMPT')->sole();
    expect($only->fresh())->not->toBeNull()
        ->and([$refusal->entity_type, $refusal->entity_id, $refusal->after_state['reason']])->toBe(['terminal_supervisor_schedules', $only->id, 'last_supervisor']);

    rosterEntry($this->samir, $this->day);
    roster('DELETE', "/{$only->id}")->assertNoContent();
    expect(AuditLog::query()->where('action', 'DELETE')->sole()->entity_id)->toBe($only->id);
});

it('does not count a supervisor who was deactivated, and lets their entry go', function () {
    confirmedYardPlan($this->unit->terminal_id);
    $active = rosterEntry($this->ali, $this->day);
    $gone = rosterEntry($this->samir, $this->day);
    $this->samir->update(['is_active' => false]);

    roster('DELETE', "/{$active->id}")->assertStatus(409);
    roster('DELETE', "/{$gone->id}")->assertNoContent();
});

it('lets the last supervisor go when the shift has no yard work', function (Closure $entry) {
    roster('DELETE', '/'.$entry()->id)->assertNoContent();
})->with([
    'no ship at all' => [fn () => rosterEntry(test()->ali, test()->day)],
    'the ship comes later' => [function () {
        confirmedYardPlan(test()->unit->terminal_id);

        return rosterEntry(test()->ali, test()->night);
    }],
    'the ship has left' => [function () {
        confirmedYardPlan(test()->unit->terminal_id);

        return rosterEntry(test()->ali, test()->day, '2027-03-03');
    }],
    'the ship is at another terminal' => [function () {
        confirmedYardPlan(OrganizationUnit::factory()->create()->terminal_id);

        return rosterEntry(test()->ali, test()->day);
    }],
    'the work is done' => [function () {
        $task = confirmedYardPlan(test()->unit->terminal_id, test()->ali)['yard'];
        DB::table('actual_status_updates')->insert(['client_event_id' => fake()->uuid(), 'plan_component_id' => $task->id, 'component_type' => ComponentType::TerminalOps->value, 'reported_by' => test()->ali->id, 'status' => 'DONE', 'reported_at' => now(), 'client_sent_at' => now(), 'received_at' => now(), 'sync_source' => 'TABLET']);

        return rosterEntry(test()->ali, test()->day);
    }],
    'the shift is over' => [function () {
        confirmedYardPlan(test()->unit->terminal_id);
        $entry = rosterEntry(test()->ali, test()->day);
        test()->travelTo(CarbonImmutable::parse('2027-03-02 16:00', 'Africa/Cairo')->utc());

        return $entry;
    }],
]);

it('keeps the last supervisor of the running shift while a ship is late', function () {
    $task = confirmedYardPlan($this->unit->terminal_id)['yard'];
    $task->update(['planned_start' => '2027-03-01 02:00:00', 'planned_end' => '2027-03-01 20:00:00']);

    roster('DELETE', '/'.rosterEntry($this->ali, $this->night)->id)->assertStatus(409);
    roster('DELETE', '/'.rosterEntry($this->ali, $this->day)->id)->assertNoContent();
});

it('keeps the last supervisor of the running shift while a ship that came early is worked, and of the shifts until its plan', function () {
    $task = confirmedYardPlan($this->unit->terminal_id, $this->ali)['yard'];
    $task->update(['planned_start' => '2027-03-03 15:00:00', 'planned_end' => '2027-03-03 20:00:00']);
    $entries = [rosterEntry($this->ali, $this->night), rosterEntry($this->ali, $this->day)];
    DB::table('actual_status_updates')->insert(['client_event_id' => fake()->uuid(), 'plan_component_id' => $task->id, 'component_type' => ComponentType::TerminalOps->value, 'reported_by' => $this->ali->id, 'status' => 'STARTED', 'reported_at' => now(), 'client_sent_at' => now(), 'received_at' => now(), 'sync_source' => 'TABLET']);

    foreach ($entries as $entry) {
        roster('DELETE', "/{$entry->id}")->assertStatus(409);
    }
});

it('is not blocked by the entries a supervisor has at the terminal they left', function () {
    $old = rosterEntry($this->ali, $this->day, '2027-03-05');
    $new = OrganizationUnit::factory()->create();
    DB::table('user_role_assignments')->where('user_id', $this->ali->id)->update(['organization_unit_id' => $new->id]);
    app('auth')->forgetGuards();

    $this->actingAs(makeUserWithRole(Role::TerminalAdmin, unit: $new), 'web')
        ->postJson("/api/v1/terminals/{$new->terminal_id}/supervisor-schedules", ['entries' => [['user_id' => $this->ali->id, 'shift_date' => '2027-03-05', 'port_shift_id' => $this->day->id]]])
        ->assertCreated();
    expect($old->fresh())->not->toBeNull();
});

it('refuses to remove a past entry, an unknown one and one of another terminal', function () {
    roster('DELETE', '/'.rosterEntry($this->ali, $this->day, '2027-03-01')->id)->assertStatus(422)->assertJsonPath('errors.shift_date', ['errors.schedules.past_date']);
    roster('DELETE', '/999999')->assertNotFound();
    roster('DELETE', '/'.TerminalSupervisorSchedule::factory()->create(['shift_date' => '2027-03-05'])->id)->assertNotFound();
});

it('lets the office read and only the administrator of the terminal write', function () {
    $body = ['entries' => [['user_id' => $this->ali->id, 'shift_date' => '2027-03-05', 'port_shift_id' => $this->day->id]]];
    $entry = rosterEntry($this->ali, $this->day);

    foreach ([Role::TerminalOfficer, Role::PortStaff, Role::PortGm] as $role) {
        $user = makeUserWithRole($role, unit: $role->isTerminalScoped() ? $this->unit : null);
        roster('GET', '?from=2027-03-01&to=2027-03-07', user: $user)->assertOk();
        roster('POST', body: $body, user: $user)->assertForbidden();
        roster('DELETE', "/{$entry->id}", user: $user)->assertForbidden();
    }

    foreach ([$this->ali, makeUserWithRole(Role::TerminalAdmin)] as $user) {
        roster('GET', '?from=2027-03-01&to=2027-03-07', user: $user)->assertForbidden();
        roster('POST', body: $body, user: $user)->assertForbidden();
    }

    app('auth')->forgetGuards();
    $this->getJson("/api/v1/terminals/{$this->unit->terminal_id}/supervisor-schedules")->assertUnauthorized();
});

it('says who is on shift at a time, in port time', function () {
    rosterEntry($this->ali, $this->night);
    rosterEntry($this->samir, $this->day);
    $onShift = function (string $query): array {
        app('auth')->forgetGuards();

        return collect($this->actingAs($this->admin, 'web')->getJson("/api/v1/terminals/{$this->unit->terminal_id}/supervisors{$query}")->assertOk()->json('data'))
            ->where('on_shift', true)->pluck('name')->all();
    };

    expect($onShift(''))->toBe(['Ali'])
        ->and($onShift('?at=2027-03-02T05:59:59Z'))->toBe(['Ali'])
        ->and($onShift('?at=2027-03-02T06:00:00Z'))->toBe(['Samir'])
        ->and($onShift('?at=2027-03-02T14:00:00Z'))->toBe([]);
    $this->getJson("/api/v1/terminals/{$this->unit->terminal_id}/supervisors?at=2027-03-02T06:00:00")->assertStatus(422);
});
