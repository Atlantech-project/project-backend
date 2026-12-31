<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Models\User;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * P5-M4: GET /api/v1/terminals/{terminal}/operations-tasks and /supervisors, what the terminal's office reads before it assigns.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    usePortProfile();
    $this->unit = OrganizationUnit::factory()->create();
    $this->terminalId = $this->unit->terminal_id;
    $this->officer = makeUserWithRole(Role::TerminalOfficer, unit: $this->unit);
    $this->ali = makeUserWithRole(Role::TerminalSupervisor, ['name' => 'Ali'], $this->unit);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function officeReads(string $path, ?User $user = null, ?int $terminalId = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user ?? test()->officer, 'web')->getJson('/api/v1/terminals/'.($terminalId ?? test()->terminalId)."/{$path}");
}

function reportedAs(PlanComponent $task, string ...$statuses): void
{
    foreach ($statuses as $status) {
        ActualStatusUpdate::factory()->create([
            'plan_component_id' => $task->id, 'component_type' => ComponentType::TerminalOps,
            'reported_by' => $task->assigned_user_id, 'status' => $status,
        ]);
    }
}

it('lists the open yard tasks of the terminal, the next one first, with the ship and who is on it', function () {
    $later = confirmedYardPlan($this->terminalId, $this->ali);
    $later['yard']->update(['planned_start' => '2027-03-02 09:00:00', 'assigned_by' => $this->officer->id]);
    $next = confirmedYardPlan($this->terminalId);
    confirmedYardPlan(Terminal::factory()->create()->id);

    $response = officeReads('operations-tasks')->assertOk()->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 2]);

    expect($response->json('data.*.id'))->toBe([$next['yard']->id, $later['yard']->id])
        ->and($response->json('data.0'))->toBe([
            'id' => $next['yard']->id,
            'version' => VersionToken::of($next['yard']),
            'status' => 'UNASSIGNED',
            'vessel' => ['id' => $next['request']->vessel_id, 'name' => 'MSC Aurora'],
            'berth' => ['id' => $next['berth']->berth_id, 'code' => $next['berth']->berth->code],
            'planned_start' => '2027-03-02T06:00:00.000000Z',
            'planned_end' => '2027-03-03T02:00:00.000000Z',
            'berthing_request_id' => $next['request']->id,
            'operational_plan_id' => $next['plan']->id,
            'supervisor' => null,
            'assigned_by' => null,
            'assigned_at' => null,
            'attention' => 'UNASSIGNED',
        ])
        ->and($response->json('data.1.supervisor'))->toBe(['id' => $this->ali->id, 'name' => 'Ali', 'is_available' => true])
        ->and($response->json('data.1.assigned_by.id'))->toBe($this->officer->id)
        ->and($response->json('data.1.attention'))->toBeNull();
});

it('shows the reported status and moves a finished task to the done list', function () {
    $started = confirmedYardPlan($this->terminalId, $this->ali)['yard'];
    reportedAs($started, 'STARTED');
    $done = confirmedYardPlan($this->terminalId, $this->ali);
    reportedAs($done['yard'], 'STARTED', 'DONE');
    $done['plan']->update(['status' => OperationalPlanStatus::Completed]);
    confirmedYardPlan($this->terminalId, $this->ali)['plan']->update(['status' => OperationalPlanStatus::Cancelled]);

    expect(officeReads('operations-tasks')->json('data.*.status'))->toBe(['STARTED'])
        ->and(officeReads('operations-tasks?state=done')->json('data.*.id'))->toBe([$done['yard']->id])
        ->and(officeReads('operations-tasks?state=done')->json('data.0.status'))->toBe('DONE');
});

it('filters by supervisor and by tasks with nobody on them', function () {
    $mine = confirmedYardPlan($this->terminalId, $this->ali)['yard'];
    $nobody = confirmedYardPlan($this->terminalId)['yard'];

    expect(officeReads("operations-tasks?supervisor_user_id={$this->ali->id}")->json('data.*.id'))->toBe([$mine->id])
        ->and(officeReads('operations-tasks?unassigned=1')->json('data.*.id'))->toBe([$nobody->id])
        ->and(officeReads('operations-tasks?unassigned=0')->json('data.*.id'))->toBe([$mine->id]);

    officeReads('operations-tasks?state=all')->assertStatus(422);
});

it('marks a task whose supervisor can no longer work on it, but not a finished one', function (Closure $leaves) {
    confirmedYardPlan($this->terminalId, $this->ali);
    $done = confirmedYardPlan($this->terminalId, $this->ali)['yard'];
    reportedAs($done, 'STARTED', 'DONE');
    $leaves();

    expect(officeReads('operations-tasks')->json('data.0'))->toMatchArray([
        'supervisor' => ['id' => $this->ali->id, 'name' => 'Ali', 'is_available' => false],
        'attention' => 'SUPERVISOR_UNAVAILABLE',
    ])
        ->and(officeReads('operations-tasks?state=done')->json('data.0.attention'))->toBeNull()
        ->and(officeReads('supervisors')->json('data'))->toBe([]);
})->with([
    'account deactivated' => [fn () => test()->ali->update(['is_active' => false])],
    'moved to another terminal' => [fn () => DB::table('user_role_assignments')->where('user_id', test()->ali->id)
        ->update(['organization_unit_id' => OrganizationUnit::factory()->create()->id])],
    'role ended' => [fn () => DB::table('user_role_assignments')->where('user_id', test()->ali->id)
        ->update(['active_from' => now()->subDay(), 'active_to' => now()])],
]);

it('lists the active supervisors of the terminal by name, with the open tasks each one has', function () {
    $adel = makeUserWithRole(Role::TerminalSupervisor, ['name' => 'Adel'], $this->unit);
    makeUserWithRole(Role::TerminalSupervisor, ['name' => 'Off', 'is_active' => false], $this->unit);
    makeUserWithRole(Role::TerminalSupervisor, ['name' => 'Elsewhere']);
    confirmedYardPlan($this->terminalId, $this->ali);
    confirmedYardPlan($this->terminalId, $this->ali);
    reportedAs(confirmedYardPlan($this->terminalId, $this->ali)['yard'], 'STARTED', 'DONE');

    officeReads('supervisors')->assertOk()->assertExactJson([
        'data' => [
            ['id' => $adel->id, 'name' => 'Adel', 'is_active' => true, 'open_tasks' => 0, 'on_shift' => false],
            ['id' => $this->ali->id, 'name' => 'Ali', 'is_active' => true, 'open_tasks' => 2, 'on_shift' => false],
        ],
        'meta' => ['page' => 1, 'per_page' => 25, 'total' => 2],
    ]);
});

it('reads a page with the same number of queries however many ships it holds', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        officeReads('operations-tasks')->assertOk();

        return count(DB::getQueryLog());
    };
    confirmedYardPlan($this->terminalId, $this->ali)['yard']->update(['assigned_by' => $this->officer->id]);
    $count(); // The first call also reads the officer's role, once per instance.
    $one = $count();
    confirmedYardPlan($this->terminalId, makeUserWithRole(Role::TerminalSupervisor, unit: $this->unit))['yard']
        ->update(['assigned_by' => makeUserWithRole(Role::TerminalOfficer, unit: $this->unit)->id]);
    confirmedYardPlan($this->terminalId, $this->ali);

    expect($count())->toBe($one);
});

it('is open to the office, each terminal for its own people, and closed to field users', function (string $path) {
    officeReads($path, makeUserWithRole(Role::TerminalAdmin, unit: $this->unit))->assertOk();
    officeReads($path, makeUserWithRole(Role::PortStaff))->assertOk();
    officeReads($path, makeUserWithRole(Role::TerminalOfficer))->assertForbidden();
    officeReads($path, $this->ali)->assertForbidden();

    app('auth')->forgetGuards();
    $this->getJson("/api/v1/terminals/{$this->terminalId}/{$path}")->assertUnauthorized();
})->with(['operations-tasks', 'supervisors']);
