<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\User;
use App\Modules\Dispatch\Models\NotificationLog;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\Execution\Models\SyncEventLog;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Models\PlanComponent;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * P5-O2: POST and GET /api/v1/sync/events (CT-07): each event acts once, one result per event, and a user reads their
 * own history.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    $this->travelTo('2027-03-01 12:00:00');
    $this->pilot = makeUserWithRole(Role::MarinePilot);
    $this->task = pilotComponent($this->pilot);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function pilotComponent(User $pilot): PlanComponent
{
    return confirmedPlan($pilot, null)['pilot'];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function outboxStatusEvent(int $componentId, string $status = 'STARTED', array $overrides = []): array
{
    return [
        'client_event_id' => Str::uuid()->toString(), 'type' => 'STATUS_UPDATE',
        'payload' => ['plan_component_id' => $componentId, 'new_status' => $status],
        'reported_at' => '2027-03-01T11:40:00.000000Z', 'client_sent_at' => '2027-03-01T11:59:00.000000Z', 'sync_source' => 'TABLET',
        ...$overrides,
    ];
}

/**
 * @param  list<mixed>  $events
 */
function sendEvents(User $user, array $events): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')->postJson('/api/v1/sync/events', ['events' => $events]);
}

function history(User $user, string $query = 'from=2027-03-01T00:00:00Z&to=2027-04-01T00:00:00Z'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')->getJson("/api/v1/sync/events?{$query}");
}

it('applies a status update once, however often it is sent', function () {
    $event = outboxStatusEvent($this->task->id);

    sendEvents($this->pilot, [$event])->assertOk()->assertExactJson(['results' => [['client_event_id' => $event['client_event_id'], 'result' => 'APPLIED']]]);
    sendEvents($this->pilot, [$event, $event])->assertOk()->assertJsonPath('results.0.result', 'DUPLICATE')->assertJsonPath('results.1.result', 'DUPLICATE');

    expect(ActualStatusUpdate::query()->sole()->only(['status', 'reported_by']))->toBe(['status' => 'STARTED', 'reported_by' => $this->pilot->id])
        ->and(SyncEventLog::query()->count())->toBe(1);
});

it('answers every event in order and goes on after a rejected one', function () {
    $other = pilotComponent(makeUserWithRole(Role::MarinePilot));
    $cancelled = pilotComponent($this->pilot);
    $cancelled->operationalPlan->update(['status' => OperationalPlanStatus::Cancelled]);

    $response = sendEvents($this->pilot, [
        outboxStatusEvent(999999),
        outboxStatusEvent($other->id),
        outboxStatusEvent($cancelled->id),
        outboxStatusEvent($this->task->id, 'ASSIGNED'),
        outboxStatusEvent($this->task->id, 'STARTED', ['reported_at' => 'yesterday']),
        outboxStatusEvent($this->task->id),
    ])->assertOk();

    expect($response->json('results.*.reason_code'))->toBe(['NOT_FOUND', 'NOT_ASSIGNED', 'PLAN_CANCELLED', 'INVALID_EVENT', 'INVALID_EVENT', null])
        ->and($response->json('results.5.result'))->toBe('APPLIED')
        ->and(SyncEventLog::query()->where('result', 'REJECTED')->count())->toBe(5);
});

it('acknowledges every sent row of the notification, but no push row', function () {
    $row = fn (array $columns = []) => NotificationLog::factory()->create(['user_id' => $this->pilot->id, 'related_entity_id' => $this->task->id, 'channel' => 'MOBILE', ...$columns]);
    $first = $row();
    $resend = $row();
    $push = $row(['channel' => 'PUSH']);
    $event = fn (int $id): array => outboxStatusEvent(0, 'STARTED', ['type' => 'ACKNOWLEDGE', 'payload' => ['notification_id' => $id]]);

    sendEvents($this->pilot, [$event($resend->id), $event($first->id)])
        ->assertJsonPath('results.0.result', 'APPLIED')->assertJsonPath('results.1.result', 'DUPLICATE');

    expect($first->fresh()->status->value)->toBe('ACKNOWLEDGED')
        ->and($push->fresh()->status->value)->toBe('SENT')
        ->and(SyncEventLog::query()->count())->toBe(2);

    sendEvents(makeUserWithRole(Role::TugMaster), [$event($first->id)])->assertJsonPath('results.0.reason_code', 'NOT_ASSIGNED');
});

it('refuses the whole request without a usable event id or with more than 100 events', function () {
    sendEvents($this->pilot, [outboxStatusEvent($this->task->id, 'STARTED', ['client_event_id' => 'abc'])])->assertStatus(422);
    sendEvents($this->pilot, array_map(fn () => outboxStatusEvent($this->task->id), range(1, 101)))->assertStatus(422);

    expect(SyncEventLog::query()->count())->toBe(0);
});

it('shows a user their own events of a period, newest first, with the task', function () {
    $older = outboxStatusEvent($this->task->id, 'STARTED', ['reported_at' => '2027-03-01T10:00:00Z']);
    $newer = outboxStatusEvent($this->task->id, 'DONE');
    $outside = outboxStatusEvent($this->task->id, 'DONE', ['reported_at' => '2027-02-01T10:00:00Z']);
    sendEvents($this->pilot, [$older, $newer, $outside]);

    $response = history($this->pilot)->assertOk();

    expect($response->json('data.*.client_event_id'))->toBe([$newer['client_event_id'], $older['client_event_id']])
        ->and($response->json('data.0.task.id'))->toBe($this->task->id)
        ->and($response->json('meta'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 2])
        ->and(history(makeUserWithRole(Role::MarinePilot))->json('data'))->toBe([]);
});

it('hides the task of another user in the history', function () {
    $other = pilotComponent(makeUserWithRole(Role::MarinePilot));
    sendEvents($this->pilot, [outboxStatusEvent($other->id)]);

    expect(history($this->pilot)->json('data.0.task'))->toBeNull();
});

it('refuses a period that is backwards or over 31 days, and an office role', function () {
    history($this->pilot, 'from=2027-03-01T00:00:00Z&to=2027-03-01T00:00:00Z')->assertStatus(422);
    history($this->pilot, 'from=2027-03-01T00:00:00Z&to=2027-04-02T00:00:00Z')->assertStatus(422);
    history($this->pilot, '')->assertStatus(422);
    sendEvents(makeUserWithRole(Role::PortStaff), [])->assertForbidden();
});

it('purges events older than 12 months', function () {
    sendEvents($this->pilot, [outboxStatusEvent($this->task->id)]);
    $this->travel(13)->months();
    sendEvents($this->pilot, [outboxStatusEvent($this->task->id, 'DONE')]);

    $this->artisan('sync:purge-events')->assertSuccessful();

    expect(SyncEventLog::query()->count())->toBe(1);
});
