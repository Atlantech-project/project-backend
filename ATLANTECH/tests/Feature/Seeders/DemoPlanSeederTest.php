<?php

use App\Modules\Access\Models\User;
use App\Modules\Plan\Models\PlanComponent;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;

/*
 * P5-O1: the demo plan gives `pilot.01` and `tugmaster.01` one task each on the tablet, and a second run adds nothing.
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

    expect(PlanComponent::query()->count())->toBe(3);
});
