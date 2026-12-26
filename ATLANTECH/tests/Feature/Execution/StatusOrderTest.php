<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\User;
use App\Modules\Plan\Models\PlanComponent;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * P5-O4: a task's status only moves ASSIGNED, STARTED, DONE, and the last DONE completes the plan and the request.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    $this->pilot = makeUserWithRole(Role::MarinePilot);
    $this->master = makeUserWithRole(Role::TugMaster);
    $this->mine = confirmedPlan($this->pilot, $this->master);
    DB::table('berthing_requests')->where('id', $this->mine['request']->id)->update(['status' => 'PLAN_CONFIRMED']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function reportTaskStatus(User $user, PlanComponent $task, string $status): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')->postJson('/api/v1/sync/events', ['events' => [[
        'client_event_id' => Str::uuid()->toString(), 'type' => 'STATUS_UPDATE',
        'payload' => ['plan_component_id' => $task->id, 'new_status' => $status],
        'reported_at' => now()->toIso8601ZuluString(), 'client_sent_at' => now()->toIso8601ZuluString(), 'sync_source' => 'MOBILE',
    ]]]);
}

it('never skips a status or goes back, and says where the task is', function () {
    $task = $this->mine['pilot'];

    reportTaskStatus($this->pilot, $task, 'DONE')->assertJsonPath('results.0.reason_code', 'ILLEGAL_TRANSITION')->assertJsonPath('results.0.current.status', 'ASSIGNED');
    reportTaskStatus($this->pilot, $task, 'STARTED')->assertJsonPath('results.0.result', 'APPLIED');
    reportTaskStatus($this->pilot, $task, 'STARTED')->assertJsonPath('results.0.current.status', 'STARTED');
    reportTaskStatus($this->pilot, $task, 'DONE')->assertJsonPath('results.0.result', 'APPLIED');
    reportTaskStatus($this->pilot, $task, 'STARTED')->assertJsonPath('results.0.current.status', 'DONE');

    expect(DB::table('actual_status_updates')->orderBy('id')->pluck('status')->all())->toBe(['STARTED', 'DONE']);
});

it('completes the plan and the request with the last field task', function () {
    $planStatus = fn () => DB::table('operational_plans')->where('id', $this->mine['plan']->id)->value('status');
    $requestStatus = fn () => DB::table('berthing_requests')->where('id', $this->mine['request']->id)->value('status');

    reportTaskStatus($this->pilot, $this->mine['pilot'], 'STARTED');
    reportTaskStatus($this->pilot, $this->mine['pilot'], 'DONE');

    expect($planStatus())->toBe('CONFIRMED')->and($requestStatus())->toBe('PLAN_CONFIRMED');

    reportTaskStatus($this->master, $this->mine['tug'], 'STARTED');
    reportTaskStatus($this->master, $this->mine['tug'], 'DONE')->assertJsonPath('results.0.result', 'APPLIED');

    expect($planStatus())->toBe('COMPLETED')
        ->and($requestStatus())->toBe('COMPLETED')
        ->and(DB::table('berthing_request_status_histories')->where('berthing_request_id', $this->mine['request']->id)->where('to_status', 'COMPLETED')->value('changed_by'))->toBe($this->master->id)
        ->and(DB::table('audit_logs')->where('entity_type', 'operational_plans')->where('entity_id', $this->mine['plan']->id)->count())->toBe(1);
});
