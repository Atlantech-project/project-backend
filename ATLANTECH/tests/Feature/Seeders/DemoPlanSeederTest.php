<?php

use App\Modules\Access\Models\User;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;

/*
 * P5-O1: the demo plan gives `pilot.01` and `tugmaster.01` one task each on the tablet, the plan has a yard task without a
 * supervisor, and a second run adds nothing.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['seeding.demo_port' => true, 'seeding.demo_user_password' => null]);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

it('assigns one task to the pilot and one to the tug master, once', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    foreach (['pilot.01' => 'PILOT', 'tugmaster.01' => 'TUG'] as $username => $type) {
        $user = User::query()->where('username', $username)->sole();
        $user->forceFill(['must_change_password' => false])->save();
        app('auth')->forgetGuards();

        $response = $this->actingAs($user, 'web')->getJson('/api/v1/sync/changes')->assertOk();

        expect($response->json('tasks.*.component_type'))->toBe([$type])
            ->and($response->json('tasks.0.plan_status'))->toBe('CONFIRMED')
            ->and($response->json('tasks.0.pilot.id'))->not->toBeNull()
            ->and($response->json('notifications.*.related_entity.id'))->toBe($response->json('tasks.*.id'));
    }

    expect(PlanComponent::query()->count())->toBe(4);
});

it('can depart once the tasks of the seeded plan are done', function () {
    $this->seed(DatabaseSeeder::class);
    $yard = PlanComponent::query()->where('component_type', ComponentType::TerminalOps)->sole();
    $request = $yard->operationalPlan->berthingRequest;

    expect($yard->assigned_user_id)->toBeNull()
        ->and($yard->terminal_id)->toBe($request->requested_terminal_id);

    $staff = User::query()->where('username', 'port.staff')->sole();
    $staff->forceFill(['must_change_password' => false])->save();
    $supervisor = User::query()->where('username', 'terminal.supervisor')->sole();
    $yard->update(['assigned_user_id' => $supervisor->id, 'assigned_at' => now()]);

    foreach (PlanComponent::query()->where('component_type', '!=', ComponentType::Berth)->get() as $task) {
        ActualStatusUpdate::factory()->create([
            'plan_component_id' => $task->id, 'component_type' => $task->component_type, 'status' => 'DONE', 'reported_by' => $task->assigned_user_id,
        ]);
    }

    $this->actingAs($staff, 'web')
        ->postJson("/api/v1/berthing-requests/{$request->id}/departure", ['version' => VersionToken::of($request->fresh())])
        ->assertOk()->assertJsonPath('status', 'COMPLETED');
});
