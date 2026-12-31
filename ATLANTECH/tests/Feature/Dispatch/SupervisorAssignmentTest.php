<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Models\User;
use App\Modules\Access\Models\UserRoleAssignment;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Enums\PlanComponentReservationState;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Realtime\Sse\SseEventStore;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * P5-M4: POST /api/v1/terminals/{terminal}/supervisor-assignments, the first assignment, the change and the shift handover of
 * the yard tasks, and what the tablets and the office learn of it.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    Redis::connection()->del(config('realtime.stream_key'));

    usePortProfile();
    $this->travelTo('2027-03-01 08:00:00');
    $this->unit = OrganizationUnit::factory()->create();
    $this->terminalId = $this->unit->terminal_id;
    $this->officer = makeUserWithRole(Role::TerminalOfficer, unit: $this->unit);
    $this->ali = makeUserWithRole(Role::TerminalSupervisor, unit: $this->unit);
    $this->samir = makeUserWithRole(Role::TerminalSupervisor, unit: $this->unit);
    $this->travel(1)->minutes();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * @param  list<PlanComponent>  $tasks
 */
function assignSupervisor(int $supervisorId, array $tasks, ?User $actor = null, ?int $terminalId = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($actor ?? test()->officer, 'web')->postJson('/api/v1/terminals/'.($terminalId ?? test()->terminalId).'/supervisor-assignments', [
        'supervisor_user_id' => $supervisorId,
        'tasks' => array_map(fn (PlanComponent $task): array => ['id' => $task->id, 'version' => VersionToken::of($task)], $tasks),
    ]);
}

function reportFromTablet(User $user, PlanComponent $task, string $status): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')->postJson('/api/v1/sync/events', ['events' => [[
        'client_event_id' => (string) Str::uuid(),
        'type' => 'STATUS_UPDATE',
        'payload' => ['plan_component_id' => $task->id, 'new_status' => $status],
        'reported_at' => now()->toIso8601ZuluString(),
        'client_sent_at' => now()->toIso8601ZuluString(),
        'sync_source' => 'TABLET',
    ]]]);
}

function tabletTasks(User $user): array
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')->getJson('/api/v1/sync/changes')->assertOk()->json('tasks');
}

/**
 * @return list<array{action: string, reason: string, entity_id: int|null}>
 */
function refusedAttempts(): array
{
    return AuditLog::query()->where('action', 'REJECTED_ATTEMPT')->orderBy('id')->get()
        ->map(fn (AuditLog $row): array => ['type' => $row->entity_type, 'id' => $row->entity_id, 'reason' => $row->after_state['reason']])->all();
}

it('puts a supervisor on a yard task that has none, with the officer, the time and one audit row', function () {
    $task = confirmedYardPlan($this->terminalId)['yard'];

    assignSupervisor($this->ali->id, [$task])->assertOk()
        ->assertJsonPath('data.0.id', $task->id)
        ->assertJsonPath('data.0.status', 'ASSIGNED')
        ->assertJsonPath('data.0.supervisor', ['id' => $this->ali->id, 'name' => $this->ali->name, 'is_available' => true])
        ->assertJsonPath('data.0.assigned_by', ['id' => $this->officer->id, 'name' => $this->officer->name])
        ->assertJsonPath('data.0.assigned_at', '2027-03-01T08:01:00.000000Z')
        ->assertJsonPath('data.0.attention', null)
        ->assertJsonPath('data.0.version', VersionToken::of($task->fresh()));

    $audit = AuditLog::query()->where('entity_type', 'plan_components')->sole();

    expect($task->fresh())->assigned_user_id->toBe($this->ali->id)->assigned_by->toBe($this->officer->id)
        ->and($audit->action->value)->toBe('UPDATE')
        ->and($audit->entity_id)->toBe($task->id)
        ->and($audit->actor_id)->toBe($this->officer->id)
        ->and($audit->before_state['assigned_user_id'])->toBeNull()
        ->and($audit->after_state['assigned_user_id'])->toBe($this->ali->id);
});

it('hands several ships over at once, and a started one stays started with its first reporter', function () {
    $first = confirmedYardPlan($this->terminalId, $this->ali)['yard'];
    $second = confirmedYardPlan($this->terminalId, $this->ali)['yard'];
    $previousOfficer = makeUserWithRole(Role::TerminalOfficer, unit: $this->unit);
    PlanComponent::query()->whereKey([$first->id, $second->id])->update(['assigned_by' => $previousOfficer->id, 'assigned_at' => '2027-03-01 07:00:00', 'updated_at' => $first->updated_at]);
    reportFromTablet($this->ali, $first, 'STARTED')->assertJsonPath('results.0.result', 'APPLIED');

    $response = assignSupervisor($this->samir->id, [$second, $first])->assertOk();

    expect($response->json('data.*.id'))->toBe([$second->id, $first->id])
        ->and($response->json('data.*.status'))->toBe(['ASSIGNED', 'STARTED'])
        ->and(ActualStatusUpdate::query()->sole()->reported_by)->toBe($this->ali->id)
        ->and(AuditLog::query()->where('entity_type', 'plan_components')->count())->toBe(2);

    foreach ([$first, $second] as $task) {
        $audit = AuditLog::query()->where('entity_type', 'plan_components')->where('entity_id', $task->id)->sole();

        expect($task->fresh())->assigned_user_id->toBe($this->samir->id)->assigned_by->toBe($this->officer->id)
            ->and($task->fresh()->assigned_at->toDateTimeString())->toBe('2027-03-01 08:01:00')
            ->and($audit->before_state)->toMatchArray(['assigned_user_id' => $this->ali->id, 'assigned_by' => $previousOfficer->id])
            ->and($audit->after_state)->toMatchArray(['assigned_user_id' => $this->samir->id, 'assigned_by' => $this->officer->id]);
    }
});

it('lets the new supervisor finish on the tablet, refuses the old one, and the ship can depart', function () {
    $ship = confirmedYardPlan($this->terminalId, null, makeUserWithRole(Role::MarinePilot), makeUserWithRole(Role::TugMaster));
    DB::table('vessels')->where('id', $ship['request']->vessel_id)->update(['vessel_type_id' => DB::table('vessel_types')->where('code', 'CONTAINER')->value('id')]);
    DB::table('berthing_requests')->where('id', $ship['request']->id)->update(['status' => 'PLAN_CONFIRMED']);
    $pilot = User::query()->find($ship['pilot']->assigned_user_id);
    $master = User::query()->find($ship['tug']->assigned_user_id);

    assignSupervisor($this->ali->id, [$ship['yard']])->assertOk();
    expect(array_column(tabletTasks($this->ali), 'id'))->toBe([$ship['yard']->id]);
    reportFromTablet($this->ali, $ship['yard'], 'STARTED')->assertJsonPath('results.0.result', 'APPLIED');

    $this->travel(1)->minutes();
    assignSupervisor($this->samir->id, [$ship['yard']->fresh()])->assertOk();

    expect(tabletTasks($this->ali)[0]['system_label'])->toBe('OVERRIDDEN')
        ->and(tabletTasks($this->samir)[0])->toMatchArray(['id' => $ship['yard']->id, 'status' => 'STARTED', 'system_label' => null])
        ->and(tabletTasks($pilot)[0]['system_label'])->toBeNull()
        ->and(tabletTasks($master)[0]['system_label'])->toBeNull();
    reportFromTablet($this->ali, $ship['yard'], 'DONE')->assertJsonPath('results.0.reason_code', 'NOT_ASSIGNED');
    app('auth')->forgetGuards();
    $history = $this->actingAs($this->ali, 'web')->getJson('/api/v1/sync/events?from=2027-03-01T00:00:00Z&to=2027-03-02T00:00:00Z')->assertOk();
    expect($history->json('data.*.result'))->toBe(['REJECTED', 'APPLIED'])
        ->and($history->json('data.0.task.id'))->toBe($ship['yard']->id);

    foreach ([[$pilot, 'pilot'], [$master, 'tug']] as [$user, $part]) {
        reportFromTablet($user, $ship[$part], 'STARTED')->assertJsonPath('results.0.result', 'APPLIED');
        reportFromTablet($user, $ship[$part], 'DONE')->assertJsonPath('results.0.result', 'APPLIED');
    }

    $depart = function () use ($ship): TestResponse {
        app('auth')->forgetGuards();

        return test()->actingAs(makeUserWithRole(Role::PortStaff), 'web')->postJson("/api/v1/berthing-requests/{$ship['request']->id}/departure", ['version' => VersionToken::of($ship['request']->fresh())]);
    };
    $depart()->assertStatus(409)->assertJsonPath('message_key', 'errors.berthing_requests.tasks_open');
    reportFromTablet($this->samir, $ship['yard'], 'DONE')->assertJsonPath('results.0.result', 'APPLIED');
    $depart()->assertOk()->assertJsonPath('status', 'COMPLETED');
});

it('tells the terminal\'s office of each changed task after the commit, and nobody after a refusal', function () {
    $task = confirmedYardPlan($this->terminalId)['yard'];
    $done = confirmedYardPlan($this->terminalId, $this->ali)['yard'];
    reportFromTablet($this->ali, $done, 'STARTED');
    reportFromTablet($this->ali, $done, 'DONE');
    $events = fn (): array => array_values(array_filter(app(SseEventStore::class)->wait('0-0', 10), fn ($entry): bool => $entry->event === 'ASSIGNMENT_CHANGED'));

    assignSupervisor($this->samir->id, [$task, $done])->assertStatus(409);
    expect($events())->toBe([]);

    assignSupervisor($this->samir->id, [$task])->assertOk();
    [$event] = $events();

    expect($events())->toHaveCount(1)
        ->and(json_decode($event->data, true))->toMatchArray(['entity' => 'plan_component', 'id' => $task->id, 'operational_plan_id' => $task->operational_plan_id, 'component_type' => 'TERMINAL_OPS'])
        ->and($event->audience->terminalId)->toBe($this->terminalId)
        ->and($event->audience->roles)->toContain('TERMINAL_OFFICER', 'TERMINAL_ADMIN');
});

it('saves the officer\'s choice also when the task already has that supervisor, without a change on the tablet (P5-M5)', function () {
    $task = confirmedYardPlan($this->terminalId, $this->ali)['yard'];

    assignSupervisor($this->ali->id, [$task])->assertOk()->assertJsonPath('data.0.assigned_by.id', $this->officer->id);

    expect($task->fresh())->assigned_user_id->toBe($this->ali->id)->assigned_by->toBe($this->officer->id)
        ->and(AuditLog::query()->where('entity_type', 'plan_components')->count())->toBe(1)
        ->and(DB::table('task_labels')->count())->toBe(0);
});

it('refuses a stale version, names the task, and saves none of the others', function () {
    $fresh = confirmedYardPlan($this->terminalId)['yard'];
    $stale = confirmedYardPlan($this->terminalId)['yard'];
    $this->travel(1)->minutes();
    assignSupervisor($this->ali->id, [$stale])->assertOk();

    assignSupervisor($this->samir->id, [$fresh, $stale])->assertStatus(409)
        ->assertJsonPath('code', 'VERSION_CONFLICT')
        ->assertJsonPath('current', ['id' => $stale->id, 'version' => VersionToken::of($stale->fresh())]);

    expect($fresh->fresh()->assigned_user_id)->toBeNull()
        ->and($stale->fresh()->assigned_user_id)->toBe($this->ali->id)
        ->and(refusedAttempts())->toBe([['type' => 'plan_components', 'id' => $stale->id, 'reason' => 'stale_version']]);
});

it('checks the version before the person and the state of the task (FR-GL-01)', function () {
    $stale = confirmedYardPlan($this->terminalId)['yard'];
    $this->travel(1)->minutes();
    assignSupervisor($this->ali->id, [$stale])->assertOk();
    reportFromTablet($this->ali, $stale, 'STARTED');
    reportFromTablet($this->ali, $stale, 'DONE');

    assignSupervisor(999_999, [$stale])->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT');
});

it('refuses a task whose work or plan has ended, and saves none of the others', function (string $case, string $reason) {
    $open = confirmedYardPlan($this->terminalId)['yard'];
    $ship = confirmedYardPlan($this->terminalId, $this->ali);
    match ($case) {
        'done' => [reportFromTablet($this->ali, $ship['yard'], 'STARTED'), reportFromTablet($this->ali, $ship['yard'], 'DONE')],
        'cancelled' => $ship['plan']->update(['status' => OperationalPlanStatus::Cancelled]),
        'completed' => $ship['plan']->update(['status' => OperationalPlanStatus::Completed]),
        'released' => $ship['yard']->update(['reservation_state' => PlanComponentReservationState::Released]),
    };

    assignSupervisor($this->samir->id, [$open, $ship['yard']->fresh()])->assertStatus(409)
        ->assertJsonPath('code', 'CONFLICT')
        ->assertJsonPath('message_key', "errors.terminal_tasks.{$reason}");

    expect($open->fresh()->assigned_user_id)->toBeNull()
        ->and($ship['yard']->fresh()->assigned_user_id)->toBe($this->ali->id)
        ->and(refusedAttempts())->toBe([['type' => 'plan_components', 'id' => $ship['yard']->id, 'reason' => $reason]]);
})->with([
    'work done' => ['done', 'done'],
    'plan cancelled' => ['cancelled', 'not_open'],
    'plan completed' => ['completed', 'not_open'],
    'released by a re-plan' => ['released', 'not_open'],
]);

it('refuses a person who is not an active supervisor of this terminal', function (Closure $person) {
    $task = confirmedYardPlan($this->terminalId)['yard'];

    assignSupervisor($person(), [$task])->assertStatus(422)
        ->assertJsonPath('errors.supervisor_user_id.0', 'errors.terminal_tasks.supervisor_unavailable');

    expect($task->fresh()->assigned_user_id)->toBeNull();
})->with([
    'inactive' => [fn () => makeUserWithRole(Role::TerminalSupervisor, ['is_active' => false], test()->unit)->id],
    'of another terminal' => [fn () => makeUserWithRole(Role::TerminalSupervisor)->id],
    'another role of this terminal' => [fn () => makeUserWithRole(Role::TerminalAdmin, unit: test()->unit)->id],
    'a pilot' => [fn () => makeUserWithRole(Role::MarinePilot)->id],
    'a supervisor whose role ended' => [function () {
        UserRoleAssignment::query()->where('user_id', test()->samir->id)->update(['active_to' => now()->addSecond()]);

        return test()->samir->id;
    }],
    'unknown' => [fn () => 999_999],
]);

it('refuses a task that is not yard work of this terminal, without saying what it is', function (Closure $task) {
    assignSupervisor($this->ali->id, [confirmedYardPlan($this->terminalId)['yard'], $task()])->assertStatus(422)
        ->assertJsonPath('errors', ['tasks.1.id' => ['validation.exists']]);

    expect(PlanComponent::query()->where('assigned_user_id', $this->ali->id)->exists())->toBeFalse();
})->with([
    'a yard task of another terminal' => [fn () => confirmedYardPlan(Terminal::factory()->create()->id)['yard']],
    'a pilot task' => [fn () => confirmedYardPlan(test()->terminalId)['pilot']->refresh()],
    'an unknown id' => [fn () => tap(confirmedYardPlan(test()->terminalId)['yard'], fn (PlanComponent $task) => $task->id = 999_999)],
]);

it('refuses a malformed body', function (array $body, string $field) {
    app('auth')->forgetGuards();

    $this->actingAs($this->officer, 'web')->postJson("/api/v1/terminals/{$this->terminalId}/supervisor-assignments", $body)
        ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJson(fn ($json) => $json->has("errors.{$field}")->etc());
})->with([
    'no supervisor' => [['tasks' => [['id' => 1, 'version' => '2027-03-01T08:00:00.000000Z']]], 'supervisor_user_id'],
    'no tasks' => [['supervisor_user_id' => 1, 'tasks' => []], 'tasks'],
    'more than 50 tasks' => [['supervisor_user_id' => 1, 'tasks' => array_map(fn (int $id): array => ['id' => $id, 'version' => '2027-03-01T08:00:00.000000Z'], range(1, 51))], 'tasks'],
    'no list' => [['supervisor_user_id' => 1, 'tasks' => ['a' => ['id' => 1, 'version' => '2027-03-01T08:00:00.000000Z']]], 'tasks'],
]);

it('refuses a task without a version, or named twice', function () {
    $task = ['id' => 1, 'version' => '2027-03-01T08:00:00.000000Z'];
    $post = fn (array $tasks): TestResponse => $this->actingAs($this->officer, 'web')->postJson("/api/v1/terminals/{$this->terminalId}/supervisor-assignments", ['supervisor_user_id' => 1, 'tasks' => $tasks])->assertStatus(422);

    expect(array_keys($post([['id' => 1]])->json('errors')))->toBe(['tasks.0.version'])
        ->and(array_keys($post([$task, $task])->json('errors')))->toBe(['tasks.0.id', 'tasks.1.id']);
});

it('is for the officer of this terminal only', function () {
    $task = confirmedYardPlan($this->terminalId)['yard'];

    foreach (array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::TerminalOfficer) as $role) {
        assignSupervisor($this->ali->id, [$task], makeUserWithRole($role, unit: $role->isTerminalScoped() ? $this->unit : null))->assertForbidden();
    }

    assignSupervisor($this->ali->id, [$task], makeUserWithRole(Role::TerminalOfficer))->assertForbidden();
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/terminals/{$this->terminalId}/supervisor-assignments")->assertUnauthorized();

    expect($task->fresh()->assigned_user_id)->toBeNull();
});

it('answers 404 for an unknown terminal and 409 for an inactive one', function () {
    $task = confirmedYardPlan($this->terminalId)['yard'];
    Terminal::query()->whereKey($this->terminalId)->update(['is_active' => false]);

    assignSupervisor($this->ali->id, [$task])->assertStatus(409)->assertJsonPath('message_key', 'errors.terminals.terminal_inactive');
    $this->actingAs(makeUserWithRole(Role::PortStaff), 'web')->getJson('/api/v1/terminals/999999/operations-tasks')->assertNotFound();
});
