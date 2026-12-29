<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\MasterData\Models\Tugboat;
use App\Modules\Plan\Enums\PlanComponentReservationState;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Enums\TerminalType;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * P5-O4: Port Staff record the departure, which completes the plan and the request.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->mine = confirmedPlan(makeUserWithRole(Role::MarinePilot), makeUserWithRole(Role::TugMaster));
    DB::table('berthing_requests')->where('id', $this->mine['request']->id)->update(['status' => 'PLAN_CONFIRMED']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function finishTask(PlanComponent $task): void
{
    ActualStatusUpdate::factory()->create([
        'plan_component_id' => $task->id, 'component_type' => $task->component_type, 'status' => 'DONE', 'reported_by' => $task->assigned_user_id,
    ]);
}

function depart(BerthingRequest $request, ?Role $role = null): TestResponse
{
    app('auth')->forgetGuards();
    $user = $role === null ? test()->staff : makeUserWithRole($role);

    return test()->actingAs($user, 'web')->postJson("/api/v1/berthing-requests/{$request->id}/departure", [
        'version' => VersionToken::of($request->fresh()),
    ]);
}

function makeContainerShip(BerthingRequest $request): void
{
    $type = DB::table('vessel_types')->where('code', 'CONTAINER')->value('id')
        ?? DB::table('vessel_types')->insertGetId(['code' => 'CONTAINER', 'name' => 'Container ship']);
    DB::table('vessels')->where('id', $request->vessel_id)->update(['vessel_type_id' => $type]);
}

it('refuses the departure while a task is open', function () {
    finishTask($this->mine['pilot']);

    depart($this->mine['request'])->assertStatus(409)->assertJsonPath('message_key', 'errors.berthing_requests.tasks_open');

    expect(DB::table('operational_plans')->where('id', $this->mine['plan']->id)->value('status'))->toBe('CONFIRMED');
});

it('completes the plan and the request once every task is done', function () {
    finishTask($this->mine['pilot']);
    finishTask($this->mine['tug']);

    depart($this->mine['request'])->assertOk()->assertJsonPath('status', 'COMPLETED');

    expect(DB::table('operational_plans')->where('id', $this->mine['plan']->id)->value('status'))->toBe('COMPLETED')
        ->and(DB::table('berthing_request_status_histories')->where('berthing_request_id', $this->mine['request']->id)->where('to_status', 'COMPLETED')->value('changed_by'))->toBe($this->staff->id);

    depart($this->mine['request'])->assertStatus(409)->assertJsonPath('message_key', 'errors.berthing_requests.illegal_transition');
});

it('waits for the yard of a container ship', function () {
    makeContainerShip($this->mine['request']);
    finishTask($this->mine['pilot']);
    finishTask($this->mine['tug']);

    depart($this->mine['request'])->assertStatus(409)->assertJsonPath('message_key', 'errors.berthing_requests.yard_open');

    $supervisor = makeUserWithRole(Role::TerminalSupervisor);
    finishTask(PlanComponent::factory()->create([
        'operational_plan_id' => $this->mine['plan']->id, 'component_type' => ComponentType::TerminalOps, 'berth_id' => null,
        'terminal_id' => $supervisor->accessScope()->terminalIds[0], 'assigned_user_id' => $supervisor->id, 'assigned_at' => now(),
    ]));

    depart($this->mine['request'])->assertOk();
});

it('has no yard part for a container ship at a terminal of another type', function () {
    makeContainerShip($this->mine['request']);
    DB::table('terminals')->where('id', $this->mine['request']->requested_terminal_id)->update(['terminal_type' => TerminalType::NonContainer->value]);
    finishTask($this->mine['pilot']);
    finishTask($this->mine['tug']);

    depart($this->mine['request'])->assertOk()->assertJsonPath('status', 'COMPLETED');
});

it('does not wait for a component that a re-plan released', function () {
    finishTask($this->mine['pilot']);
    finishTask($this->mine['tug']);
    PlanComponent::factory()->create([
        'operational_plan_id' => $this->mine['plan']->id, 'component_type' => ComponentType::Tug, 'berth_id' => null,
        'tugboat_id' => Tugboat::factory()->create()->id, 'reservation_state' => PlanComponentReservationState::Released,
    ]);

    depart($this->mine['request'])->assertOk()->assertJsonPath('status', 'COMPLETED');
});

it('does not take a released terminal task for a finished yard', function () {
    makeContainerShip($this->mine['request']);
    finishTask($this->mine['pilot']);
    finishTask($this->mine['tug']);
    PlanComponent::factory()->create([
        'operational_plan_id' => $this->mine['plan']->id, 'component_type' => ComponentType::TerminalOps, 'berth_id' => null,
        'terminal_id' => $this->mine['request']->requested_terminal_id, 'reservation_state' => PlanComponentReservationState::Released,
    ]);

    depart($this->mine['request'])->assertStatus(409)->assertJsonPath('message_key', 'errors.berthing_requests.yard_open');
});

it('is for Port Staff only', function () {
    depart($this->mine['request'], Role::TugMaster)->assertForbidden();
});
