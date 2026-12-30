<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Dispatch\Services\SupervisorAssignment;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\Execution\Services\SyncEvents;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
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

    $unit = OrganizationUnit::factory()->create();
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
 * Another process that runs the statements in a transaction, holds its locks for 0.8 seconds and commits. Returns once it holds them.
 *
 * @param  list<string>  $statements
 */
function heldElsewhere(array $statements): InvokedProcess
{
    $script = <<<'PHP'
        [$dsn, $user, $password, $statements] = json_decode(base64_decode($argv[1]), true);
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->beginTransaction();
        foreach ($statements as $sql) { $pdo->query($sql)->closeCursor(); }
        echo 'ready';
        usleep(800000);
        $pdo->commit();
        echo ' committed';
        PHP;
    $database = config('database.connections.mysql');
    $process = Process::start([PHP_BINARY, '-r', $script, base64_encode(json_encode([
        "mysql:host={$database['host']};port={$database['port']};dbname={$database['database']}",
        $database['username'], (string) $database['password'], $statements,
    ]))]);
    $deadline = microtime(true) + 10;

    while (! str_contains($process->output(), 'ready') && microtime(true) < $deadline) {
        usleep(20_000);
    }

    expect($process->output().$process->errorOutput())->toBe('ready');

    return $process;
}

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
