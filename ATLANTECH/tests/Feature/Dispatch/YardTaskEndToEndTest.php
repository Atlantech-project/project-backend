<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Models\User;
use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Models\TugMasterProfile;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * P5-M4 step 9: the yard work of a container ship over the API, from the confirmation of its plan (P4-L1) to its departure (P5-O4),
 * with a change of the supervisor in the middle.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    usePortProfile();
    $this->travelTo('2027-03-09 08:00:00');
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function calls(User $user, string $method, string $path, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')->json($method, "/api/v1/{$path}", $body)->assertOk();
}

function fieldReport(User $user, int $taskId, string $status): string
{
    $result = calls($user, 'POST', 'sync/events', ['events' => [[
        'client_event_id' => (string) Str::uuid(), 'type' => 'STATUS_UPDATE',
        'payload' => ['plan_component_id' => $taskId, 'new_status' => $status],
        'reported_at' => now()->toIso8601ZuluString(), 'client_sent_at' => now()->toIso8601ZuluString(), 'sync_source' => 'TABLET',
    ]]])->json('results.0');

    return $result['reason_code'] ?? $result['result'];
}

/**
 * P5-M1 to M3 are not built, so the pilot and the tug master are put on their tasks directly.
 */
function finishPilotAndTug(RecommendationOption $option): void
{
    $people = [ComponentType::Pilot->value => $option->pilot_user_id];
    foreach (PlanComponent::query()->whereIn('component_type', [ComponentType::Pilot, ComponentType::Tug])->get() as $part) {
        $userId = $people[$part->component_type->value] ?? TugMasterProfile::query()->where('assigned_tugboat_id', $part->tugboat_id)->value('user_id');
        $part->update(['assigned_user_id' => $userId, 'assigned_at' => now()]);
        $user = User::query()->findOrFail($userId);
        expect([fieldReport($user, $part->id, 'STARTED'), fieldReport($user, $part->id, 'DONE')])->toBe(['APPLIED', 'APPLIED']);
    }
}

it('takes a container ship from its confirmed plan to its departure through two supervisors', function () {
    $staff = makeUserWithRole(Role::PortStaff);
    $recommendation = recommendedRequest(null, 'CONTAINER', 'CONTAINER');
    $option = confirmableOption($recommendation);
    $ship = "berthing-requests/{$recommendation->berthing_request_id}";
    $unit = OrganizationUnit::factory()->create(['terminal_id' => $recommendation->terminal_id]);
    $officer = makeUserWithRole(Role::TerminalOfficer, unit: $unit);
    $ali = makeUserWithRole(Role::TerminalSupervisor, unit: $unit);
    $samir = makeUserWithRole(Role::TerminalSupervisor, unit: $unit);
    $yard = "terminals/{$recommendation->terminal_id}";

    // Reading the recommendation is the review; then the plan is confirmed.
    $shown = calls($staff, 'GET', "{$ship}/recommendation");
    $plan = calls($staff, 'POST', "{$ship}/recommendation/confirm", ['version' => $shown->json('version'), 'recommendation_option_id' => $option->id]);
    $task = collect($plan->json('components'))->firstWhere('component_type', 'TERMINAL_OPS');

    $waiting = calls($officer, 'GET', "{$yard}/operations-tasks")->json('data');
    expect(array_column($waiting, 'id'))->toBe([$task['id']])
        ->and($waiting[0])->toMatchArray(['status' => 'UNASSIGNED', 'attention' => 'UNASSIGNED', 'supervisor' => null, 'planned_start' => '2027-03-10T08:00:00.000000Z']);

    $assign = fn (User $supervisor, string $version): array => calls($officer, 'POST', "{$yard}/supervisor-assignments", ['supervisor_user_id' => $supervisor->id, 'tasks' => [['id' => $task['id'], 'version' => $version]]])->json('data.0');
    $assigned = $assign($ali, $waiting[0]['version']);
    expect(array_column(calls($ali, 'GET', 'sync/changes')->json('tasks'), 'id'))->toBe([$task['id']])
        ->and(fieldReport($ali, $task['id'], 'STARTED'))->toBe('APPLIED');

    $this->travel(1)->hours();
    expect($assign($samir, $assigned['version']))->toMatchArray(['status' => 'STARTED'])
        ->and(fieldReport($ali, $task['id'], 'DONE'))->toBe('NOT_ASSIGNED')
        ->and(fieldReport($samir, $task['id'], 'DONE'))->toBe('APPLIED');

    finishPilotAndTug($option);
    calls($staff, 'POST', "{$ship}/departure", ['version' => VersionToken::of($recommendation->berthingRequest->fresh())])->assertJsonPath('status', 'COMPLETED');
    expect(calls($officer, 'GET', "{$yard}/operations-tasks?state=done")->json('data.0.supervisor.id'))->toBe($samir->id)
        ->and(calls($officer, 'GET', "{$yard}/operations-tasks")->json('data'))->toBe([]);
});

it('does the same from the roster with no officer at all (P5-M5)', function () {
    $staff = makeUserWithRole(Role::PortStaff);
    $recommendation = recommendedRequest(null, 'CONTAINER', 'CONTAINER');
    $option = confirmableOption($recommendation);
    $ship = "berthing-requests/{$recommendation->berthing_request_id}";
    $unit = OrganizationUnit::factory()->create(['terminal_id' => $recommendation->terminal_id]);
    $admin = makeUserWithRole(Role::TerminalAdmin, unit: $unit);
    $ali = makeUserWithRole(Role::TerminalSupervisor, unit: $unit);
    $samir = makeUserWithRole(Role::TerminalSupervisor, unit: $unit);
    // The ship stays from 10:00 to 18:00 in Cairo (UTC+2), over the shift change at 14:00.
    PortShift::query()->update(['is_active' => false]);
    $shifts = array_map(fn (array $times): PortShift => PortShift::factory()->create(['start_time' => $times[0], 'end_time' => $times[1]]), [['06:00:00', '14:00:00'], ['14:00:00', '22:00:00']]);
    app('auth')->forgetGuards();
    $this->actingAs($admin, 'web')->postJson("/api/v1/terminals/{$recommendation->terminal_id}/supervisor-schedules", ['entries' => [
        ['user_id' => $ali->id, 'shift_date' => '2027-03-10', 'port_shift_id' => $shifts[0]->id],
        ['user_id' => $samir->id, 'shift_date' => '2027-03-10', 'port_shift_id' => $shifts[1]->id],
    ]])->assertCreated();

    $shown = calls($staff, 'GET', "{$ship}/recommendation");
    $plan = calls($staff, 'POST', "{$ship}/recommendation/confirm", ['version' => $shown->json('version'), 'recommendation_option_id' => $option->id]);
    $taskId = collect($plan->json('components'))->firstWhere('component_type', 'TERMINAL_OPS')['id'];

    $this->artisan('terminal-ops:assign-from-roster')->assertSuccessful();
    $this->travelTo('2027-03-10 08:05:00');
    expect(fieldReport($ali, $taskId, 'STARTED'))->toBe('APPLIED');
    finishPilotAndTug($option);

    $this->travelTo('2027-03-10 12:00:00');
    $this->artisan('terminal-ops:assign-from-roster')->assertSuccessful();
    expect(fieldReport($samir, $taskId, 'DONE'))->toBe('APPLIED');
    calls($staff, 'POST', "{$ship}/departure", ['version' => VersionToken::of($recommendation->berthingRequest->fresh())])->assertJsonPath('status', 'COMPLETED');
});
