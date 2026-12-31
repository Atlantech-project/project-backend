<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Models\User;
use App\Modules\Dispatch\Services\RosterAssignment;
use App\Modules\Dispatch\Services\SupervisorAssignment;
use App\Modules\Dispatch\Services\SupervisorRoster;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\Execution\Services\SyncEvents;
use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Models\TerminalSupervisorSchedule;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/*
 * P5-M4 lock proof: a handover against a tablet's report, another officer and a deactivation. A second PHP process holds an open
 * transaction while the code runs here, so the code really waits and then goes on. Runs on committed data, because the other process
 * cannot see uncommitted rows; the tables that were empty before the test are emptied again afterwards.
 */

beforeEach(function () {
    useSchemaDatabase();
    $this->emptyTables = collect(DB::select('select table_name as name from information_schema.tables where table_schema = database() and table_type = ?', ['BASE TABLE']))
        ->pluck('name')->filter(fn (string $table): bool => DB::table($table)->doesntExist())->values()->all();
    $this->seed(ReferenceDataSeeder::class);
    usePortProfile();

    $unit = $this->unit = OrganizationUnit::factory()->create();
    $this->officer = makeUserWithRole(Role::TerminalOfficer, unit: $unit);
    $this->ali = makeUserWithRole(Role::TerminalSupervisor, unit: $unit);
    $this->samir = makeUserWithRole(Role::TerminalSupervisor, unit: $unit);
    $this->task = confirmedYardPlan($unit->terminal_id, $this->ali)['yard'];
});

afterEach(function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($this->emptyTables as $table) {
        DB::table($table)->delete();
    }
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::disconnect();
});

/**
 * The handover to Samir, with the version read before the other process commits.
 */
function handOver(): ApiProblemException|ValidationException|null
{
    $task = test()->task;

    try {
        app(SupervisorAssignment::class)->assign((int) $task->terminal_id, test()->samir->id, [['id' => $task->id, 'version' => VersionToken::of($task)]], test()->officer, 'POST /x');
    } catch (ApiProblemException|ValidationException $refusal) {
        return $refusal;
    }

    return null;
}

/**
 * @return list<string>
 */
function reportStatements(string ...$statuses): array
{
    $task = test()->task;
    $inserts = array_map(fn (string $status): string => "INSERT INTO actual_status_updates (client_event_id, plan_component_id, component_type, reported_by, status, reported_at, client_sent_at, received_at, clock_skew_suspect, sync_source) VALUES ('".Str::uuid()."', {$task->id}, 'TERMINAL_OPS', ".test()->ali->id.", '{$status}', now(), now(), now(), 0, 'TABLET')", $statuses);

    return ["SELECT * FROM plan_components WHERE id = {$task->id} FOR UPDATE", "SELECT * FROM operational_plans WHERE id = {$task->operational_plan_id} FOR UPDATE", ...$inserts];
}

it('waits for a report that is being saved: a start goes on, the end refuses the handover', function (array $statuses, ?string $refusal) {
    $other = heldElsewhere(reportStatements(...$statuses));
    $startedAt = microtime(true);
    $answer = handOver();

    expect(microtime(true) - $startedAt)->toBeGreaterThan(0.4)
        ->and($other->wait()->output())->toBe('ready committed')
        ->and($answer?->messageKey)->toBe($refusal)
        ->and($this->task->fresh()->assigned_user_id)->toBe($refusal === null ? $this->samir->id : $this->ali->id);
})->with([
    'started' => [['STARTED'], null],
    'done' => [['STARTED', 'DONE'], 'errors.terminal_tasks.done'],
]);

it('refuses the report of the old supervisor when the handover was first', function () {
    $other = heldElsewhere([
        "SELECT * FROM plan_components WHERE id = {$this->task->id} FOR UPDATE",
        "UPDATE plan_components SET assigned_user_id = {$this->samir->id}, updated_at = now(6) WHERE id = {$this->task->id}",
    ]);
    $result = app(SyncEvents::class)->apply($this->ali, [
        'client_event_id' => (string) Str::uuid(), 'type' => 'STATUS_UPDATE',
        'payload' => ['plan_component_id' => $this->task->id, 'new_status' => 'STARTED'],
        'reported_at' => '2027-03-02T06:00:00Z', 'client_sent_at' => '2027-03-02T06:00:00Z', 'sync_source' => 'TABLET',
    ]);

    expect($other->wait()->output())->toBe('ready committed')
        ->and($result['reason_code'])->toBe('NOT_ASSIGNED')
        ->and(ActualStatusUpdate::query()->count())->toBe(0);
});

it('lets one of two officers win', function () {
    $other = heldElsewhere([
        "SELECT * FROM plan_components WHERE id = {$this->task->id} FOR UPDATE",
        "UPDATE plan_components SET assigned_user_id = {$this->officer->id}, updated_at = now(6) WHERE id = {$this->task->id}",
    ]);
    $answer = handOver();

    expect($other->wait()->output())->toBe('ready committed')
        ->and($answer?->errorCode->value)->toBe('VERSION_CONFLICT')
        ->and($this->task->fresh()->assigned_user_id)->toBe($this->officer->id);
});

it('waits for a cancellation of the plan and then refuses', function () {
    $other = heldElsewhere([
        "SELECT * FROM operational_plans WHERE id = {$this->task->operational_plan_id} FOR UPDATE",
        "UPDATE operational_plans SET status = 'CANCELLED' WHERE id = {$this->task->operational_plan_id}",
    ]);
    $answer = handOver();

    expect($other->wait()->output())->toBe('ready committed')
        ->and($answer?->messageKey)->toBe('errors.terminal_tasks.not_open')
        ->and($this->task->fresh()->assigned_user_id)->toBe($this->ali->id);
});

it('does not give a ship to a supervisor who is being deactivated', function () {
    $other = heldElsewhere([
        "SELECT * FROM users WHERE id = {$this->samir->id} FOR UPDATE",
        "UPDATE users SET is_active = 0 WHERE id = {$this->samir->id}",
    ]);
    $answer = handOver();

    expect($other->wait()->output())->toBe('ready committed')
        ->and($answer)->toBeInstanceOf(ValidationException::class)
        ->and($this->task->fresh()->assigned_user_id)->toBe($this->ali->id);
});

/*
 * The roster (P5-M5). The shift is the one in which the ship's work starts (06:00 UTC, 08:00 in Cairo).
 */
function onlySupervisorOnShift(User ...$supervisors): array
{
    test()->travelTo('2027-03-01 12:00:00');
    PortShift::query()->update(['is_active' => false]);
    $shift = PortShift::factory()->create(['start_time' => '08:00:00', 'end_time' => '16:00:00']);

    return array_map(fn (User $supervisor): TerminalSupervisorSchedule => TerminalSupervisorSchedule::factory()->create([
        'terminal_id' => test()->unit->terminal_id, 'supervisor_user_id' => $supervisor->id, 'shift_date' => '2027-03-02',
        'port_shift_id' => $shift->id, 'created_by' => test()->officer->id,
    ]), $supervisors);
}

it('does not take a ship from the supervisor an officer is choosing at that moment', function () {
    onlySupervisorOnShift($this->samir);
    $other = heldElsewhere([
        "SELECT * FROM plan_components WHERE id = {$this->task->id} FOR UPDATE",
        "UPDATE plan_components SET assigned_by = {$this->officer->id}, assigned_at = '2027-03-01 12:00:00', updated_at = now(6) WHERE id = {$this->task->id}",
    ]);
    $result = app(RosterAssignment::class)->run();

    expect($other->wait()->output())->toBe('ready committed')
        ->and($result)->toBe(['assigned' => 0, 'failed' => 0])
        ->and($this->task->fresh()->assigned_user_id)->toBe($this->ali->id);
});

it('does not move a ship whose work is reported done at that moment', function () {
    onlySupervisorOnShift($this->samir);
    $other = heldElsewhere(reportStatements('STARTED', 'DONE'));
    $result = app(RosterAssignment::class)->run();

    expect($other->wait()->output())->toBe('ready committed')
        ->and($result)->toBe(['assigned' => 0, 'failed' => 0])
        ->and($this->task->fresh()->assigned_user_id)->toBe($this->ali->id);
});

it('never lets two removals at once empty a shift with yard work', function () {
    [$ali, $samir] = onlySupervisorOnShift($this->ali, $this->samir);
    $other = heldElsewhere([
        "SELECT * FROM terminal_supervisor_schedules WHERE terminal_id = {$ali->terminal_id} AND shift_date = '2027-03-02' AND port_shift_id = {$ali->port_shift_id} ORDER BY id FOR UPDATE",
        "DELETE FROM terminal_supervisor_schedules WHERE id = {$ali->id}",
    ]);

    expect(fn () => app(SupervisorRoster::class)->remove($samir, $this->officer, 'DELETE /x'))->toThrow(ApiProblemException::class)
        ->and($other->wait()->output())->toBe('ready committed')
        ->and(TerminalSupervisorSchedule::query()->pluck('id')->all())->toBe([$samir->id]);
});
