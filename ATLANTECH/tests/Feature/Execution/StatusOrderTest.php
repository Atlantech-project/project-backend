<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\User;
use App\Modules\Plan\Models\PlanComponent;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * P5-O4: a task's status only moves ASSIGNED, STARTED, DONE; the tug is busy while its task runs.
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

it('leaves the plan and the request open when the last task is done', function () {
    foreach ([[$this->pilot, $this->mine['pilot']], [$this->master, $this->mine['tug']]] as [$user, $task]) {
        reportTaskStatus($user, $task, 'STARTED');
        reportTaskStatus($user, $task, 'DONE')->assertJsonPath('results.0.result', 'APPLIED');
    }

    expect(DB::table('operational_plans')->where('id', $this->mine['plan']->id)->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('berthing_requests')->where('id', $this->mine['request']->id)->value('status'))->toBe('PLAN_CONFIRMED');
});

it('keeps the tug busy while its task runs', function () {
    $status = fn () => DB::table('tugboats')->where('id', $this->mine['tug']->tugboat_id)->value('status');

    reportTaskStatus($this->master, $this->mine['tug'], 'STARTED');
    expect($status())->toBe('BUSY');

    reportTaskStatus($this->master, $this->mine['tug'], 'DONE');
    expect($status())->toBe('AVAILABLE');
});
