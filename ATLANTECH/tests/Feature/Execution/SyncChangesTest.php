<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\User;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Dispatch\Models\NotificationLog;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\Execution\Services\TaskLabels;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\Tugboat;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Shared\Enums\ComponentType;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * P5-O1: GET /api/v1/sync/changes (CT-07 section 4): a field user's own tasks and notifications, what changed since the
 * last token, the `system_label` values and the removed tasks.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    $this->travelTo('2027-03-01 08:00:00');
    $this->pilot = makeUserWithRole(Role::MarinePilot);
    $this->master = makeUserWithRole(Role::TugMaster);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A confirmed plan with a berth, a pilot task and one tug task.
 *
 * @return array{plan: OperationalPlan, request: BerthingRequest, berth: PlanComponent, pilot: PlanComponent, tug: PlanComponent}
 */
function confirmedPlan(?User $pilot, ?User $master): array
{
    $terminal = Terminal::factory()->create();
    $berth = Berth::factory()->create(['status' => 'ACTIVE']);
    DB::table('berth_terminals')->insert(['berth_id' => $berth->id, 'terminal_id' => $terminal->id]);
    $request = BerthingRequest::factory()->create([
        'requested_terminal_id' => $terminal->id,
        'vessel_id' => Vessel::factory()->create(['name' => 'MSC Aurora'])->id,
    ]);
    $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id]);
    $recommendation = Recommendation::factory()->create(['berthing_request_id' => $request->id, 'terminal_id' => $terminal->id, 'entry_window_proposal_id' => $proposal->id, 'status' => 'CONFIRMED']);
    $option = RecommendationOption::factory()->create(['recommendation_id' => $recommendation->id, 'terminal_id' => $terminal->id, 'berth_id' => $berth->id, 'option_rank' => 1]);
    $plan = OperationalPlan::factory()->create(['berthing_request_id' => $request->id, 'recommendation_id' => $recommendation->id, 'recommendation_option_id' => $option->id]);

    $component = fn (ComponentType $type, array $columns): PlanComponent => PlanComponent::factory()->create([
        'operational_plan_id' => $plan->id,
        'component_type' => $type,
        'berth_id' => null,
        'planned_start' => '2027-03-02 06:00:00',
        'planned_end' => '2027-03-02 18:00:00',
        ...$columns,
    ]);

    return [
        'plan' => $plan,
        'request' => $request,
        'berth' => $component(ComponentType::Berth, ['berth_id' => $berth->id]),
        'pilot' => $component(ComponentType::Pilot, ['assigned_user_id' => $pilot?->id, 'assigned_at' => now()]),
        'tug' => $component(ComponentType::Tug, ['tugboat_id' => Tugboat::factory()->create()->id, 'assigned_user_id' => $master?->id, 'assigned_at' => now()]),
    ];
}

function fetchChanges(User $user, ?string $since = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')->getJson('/api/v1/sync/changes'.($since === null ? '' : "?since={$since}"));
}

it('gives a field user their own tasks only, with the vessel, berth, tugs and pilot', function () {
    $mine = confirmedPlan($this->pilot, $this->master);
    confirmedPlan(makeUserWithRole(Role::MarinePilot), null);

    $response = fetchChanges($this->pilot)->assertOk();

    expect($response->json('tasks'))->toHaveCount(1)
        ->and($response->json('tasks.0'))->toMatchArray([
            'id' => $mine['pilot']->id,
            'component_type' => 'PILOT',
            'status' => 'ASSIGNED',
            'plan_status' => 'CONFIRMED',
            'system_label' => null,
            'planned_start' => '2027-03-02T06:00:00.000000Z',
        ])
        ->and($response->json('tasks.0.vessel.name'))->toBe('MSC Aurora')
        ->and($response->json('tasks.0.berth.id'))->toBe($mine['berth']->berth_id)
        ->and($response->json('tasks.0.tugboats.0.id'))->toBe($mine['tug']->tugboat_id)
        ->and($response->json('tasks.0.pilot'))->toBe(['id' => $this->pilot->id, 'name' => $this->pilot->name])
        ->and($response->json('tasks.0.version'))->toBe('2027-03-01T08:00:00.000000Z')
        ->and($response->json('removed'))->toBe([])
        ->and($response->json('sync_token'))->toStartWith('v1.')
        ->and(fetchChanges($this->master)->json('tasks.*.id'))->toBe([$mine['tug']->id]);
});

it('sends only what changed since the token, with the latest status', function () {
    $mine = confirmedPlan($this->pilot, $this->master);
    $this->travel(1)->minutes();
    $token = fetchChanges($this->pilot)->json('sync_token');

    $this->travel(1)->minutes();
    expect(fetchChanges($this->pilot, $token)->json('tasks'))->toBe([]);

    ActualStatusUpdate::factory()->create(['plan_component_id' => $mine['pilot']->id, 'component_type' => ComponentType::Pilot, 'status' => 'STARTED', 'reported_by' => $this->pilot->id]);

    expect(fetchChanges($this->pilot, $token)->json('tasks.0.status'))->toBe('STARTED');
});

it('labels a moved task UPDATED until the user answers it', function () {
    $mine = confirmedPlan($this->pilot, $this->master);
    $this->travel(1)->minutes();
    $token = fetchChanges($this->pilot)->json('sync_token');
    $this->travel(1)->minutes();

    $mine['pilot']->update(['planned_start' => '2027-03-02 07:00:00']);

    expect(fetchChanges($this->pilot, $token)->json('tasks.0.system_label'))->toBe('UPDATED');

    app(TaskLabels::class)->clearUpdated($mine['pilot']->id, $this->pilot->id);

    expect(fetchChanges($this->pilot)->json('tasks.0.system_label'))->toBeNull();
});

it('labels the pilot task UPDATED when the tug of the plan changes', function () {
    $mine = confirmedPlan($this->pilot, $this->master);

    $mine['tug']->update(['tugboat_id' => Tugboat::factory()->create()->id]);

    expect(fetchChanges($this->pilot)->json('tasks.0.system_label'))->toBe('UPDATED')
        ->and(fetchChanges($this->master)->json('tasks.0.system_label'))->toBe('UPDATED');
});

it('keeps a re-assigned task as OVERRIDDEN for 24 hours, then names it in removed once', function () {
    $mine = confirmedPlan($this->pilot, $this->master);
    $other = makeUserWithRole(Role::MarinePilot);
    $this->travel(1)->minutes();
    $token = fetchChanges($this->pilot)->json('sync_token');
    $this->travel(1)->minutes();

    $mine['pilot']->update(['assigned_user_id' => $other->id]);

    expect(fetchChanges($this->pilot, $token)->json('tasks.0.system_label'))->toBe('OVERRIDDEN')
        ->and(fetchChanges($other)->json('tasks.0.system_label'))->toBeNull();

    $this->travel(23)->hours();
    $later = fetchChanges($this->pilot, $token);
    expect($later->json('removed'))->toBe([]);
    $token = $later->json('sync_token');

    $this->travel(2)->hours();
    $removed = fetchChanges($this->pilot, $token);

    expect($removed->json('tasks'))->toBe([])
        ->and($removed->json('removed'))->toBe([['entity' => 'plan_component', 'id' => $mine['pilot']->id]])
        ->and(fetchChanges($this->pilot)->json())->toMatchArray(['tasks' => [], 'removed' => []]);

    $this->travel(1)->minutes();
    expect(fetchChanges($this->pilot, $removed->json('sync_token'))->json('removed'))->toBe([]);
});

it('labels the tasks of a cancelled plan CANCELLED for 24 hours, then removes them', function () {
    $mine = confirmedPlan($this->pilot, $this->master);
    $this->travel(1)->minutes();
    $token = fetchChanges($this->pilot)->json('sync_token');
    $this->travel(1)->minutes();

    $mine['plan']->update(['status' => OperationalPlanStatus::Cancelled]);

    $cancelled = fetchChanges($this->pilot, $token);
    expect($cancelled->json('tasks.0.system_label'))->toBe('CANCELLED')
        ->and($cancelled->json('tasks.0.plan_status'))->toBe('CANCELLED');

    $this->travel(25)->hours();

    expect(fetchChanges($this->pilot, $cancelled->json('sync_token'))->json('removed'))->toBe([['entity' => 'plan_component', 'id' => $mine['pilot']->id]]);
});

it('names an ended task in removed for an app that syncs all the time', function (string $how) {
    $mine = confirmedPlan($this->pilot, $this->master);
    $how === 'cancelled'
        ? $mine['plan']->update(['status' => OperationalPlanStatus::Cancelled])
        : $mine['pilot']->update(['assigned_user_id' => makeUserWithRole(Role::MarinePilot)->id]);

    $this->travelTo('2027-03-02 07:59:00');
    $token = fetchChanges($this->pilot)->assertJsonCount(1, 'tasks')->json('sync_token');
    $this->travelTo('2027-03-02 08:01:00');

    expect(fetchChanges($this->pilot, $token)->json('removed'))->toBe([['entity' => 'plan_component', 'id' => $mine['pilot']->id]]);
})->with(['cancelled', 'reassigned']);

it('leaves a just completed plan out of a first call', function () {
    confirmedPlan($this->pilot, $this->master)['plan']->update(['status' => OperationalPlanStatus::Completed]);

    expect(fetchChanges($this->pilot)->json('tasks'))->toBe([]);
});

it('leaves a completed plan out of a first call but sends its completion to a later one', function () {
    $mine = confirmedPlan($this->pilot, $this->master);
    $this->travel(1)->minutes();
    $token = fetchChanges($this->pilot)->json('sync_token');
    $this->travel(48)->hours();

    $mine['plan']->update(['status' => OperationalPlanStatus::Completed]);
    $this->travel(48)->hours();

    expect(fetchChanges($this->pilot, $token)->json('tasks.0.plan_status'))->toBe('COMPLETED')
        ->and(fetchChanges($this->pilot)->json('tasks'))->toBe([]);
});

it('sends the user their own notifications, without the push copies', function () {
    $inApp = NotificationLog::factory()->create(['user_id' => $this->pilot->id, 'channel' => 'MOBILE']);
    NotificationLog::factory()->create(['user_id' => $this->pilot->id, 'channel' => 'PUSH']);
    NotificationLog::factory()->create(['user_id' => $this->master->id, 'channel' => 'MOBILE']);

    $first = fetchChanges($this->pilot);

    expect($first->json('notifications.*.id'))->toBe([$inApp->id]);

    $this->travel(1)->minutes();
    $token = fetchChanges($this->pilot)->json('sync_token');
    $this->travel(1)->minutes();
    expect(fetchChanges($this->pilot, $token)->json('notifications'))->toBe([]);

    $inApp->update(['status' => 'ACKNOWLEDGED', 'acknowledged_at' => now()]);

    expect(fetchChanges($this->pilot, $token)->json('notifications.0.status'))->toBe('ACKNOWLEDGED');
});

it('holds a terminal supervisor to their own terminal', function () {
    $supervisor = makeUserWithRole(Role::TerminalSupervisor);
    $mine = confirmedPlan(null, null);
    $own = $supervisor->accessScope()->terminalIds[0];
    $task = fn (int $terminalId): PlanComponent => PlanComponent::factory()->create([
        'operational_plan_id' => $mine['plan']->id, 'component_type' => ComponentType::TerminalOps, 'berth_id' => null,
        'terminal_id' => $terminalId, 'assigned_user_id' => $supervisor->id, 'assigned_at' => now(),
    ]);
    $visible = $task($own);
    $task(Terminal::factory()->create()->id);

    expect(fetchChanges($supervisor)->json('tasks.*.id'))->toBe([$visible->id]);
});

it('refuses a token it cannot read, an office role and a visitor', function () {
    fetchChanges($this->pilot, 'tok_131')->assertStatus(422)->assertJsonPath('errors.since.0', fn (mixed $message): bool => $message !== null);
    fetchChanges(makeUserWithRole(Role::PortStaff))->assertForbidden();

    app('auth')->forgetGuards();
    $this->getJson('/api/v1/sync/changes')->assertUnauthorized();
});
