<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * `GET /operational-plans` (P-39): the row, the order, every filter alone and together, the terminal scope, who reads, and
 * a fixed number of queries. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    usePortProfile();

    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->north = Terminal::factory()->create(['code' => 'NORTH', 'name' => 'North Terminal']);
    $this->south = Terminal::factory()->create(['code' => 'SOUTH', 'name' => 'South Terminal']);
    $this->aurora = Vessel::factory()->create(['imo_number' => '9839430', 'name' => 'MSC Aurora']);
    $this->trader = Vessel::factory()->create(['imo_number' => '9074729', 'name' => 'Nile Trader']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A plan at the berth from 08:00 to 16:00 on the given day, confirmed at the given time.
 *
 * @param  array<string, mixed>  $attributes
 */
function listedPlan(Terminal $terminal, Vessel $vessel, string $day, string $confirmedAt, array $attributes = []): OperationalPlan
{
    $request = BerthingRequest::factory()->create([
        'requested_terminal_id' => $terminal->id, 'vessel_id' => $vessel->id, 'status' => 'PLAN_CONFIRMED', 'carrier_voyage_number' => '041E',
    ]);
    $version = Recommendation::factory()->create([
        'berthing_request_id' => $request->id, 'terminal_id' => $terminal->id, 'status' => 'CONFIRMED',
        'entry_window_proposal_id' => EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id])->id,
    ]);
    $times = ['planned_start' => "{$day} 08:00:00", 'planned_end' => "{$day} 16:00:00"];
    $option = confirmableOption($version, 1, $times, []);
    $plan = OperationalPlan::factory()->create([
        'berthing_request_id' => $request->id, 'recommendation_id' => $version->id, 'recommendation_option_id' => $option->id,
        'confirmed_by' => test()->staff->id, 'confirmed_at' => $confirmedAt, ...$attributes,
    ]);
    PlanComponent::factory()->create(['operational_plan_id' => $plan->id, 'component_type' => 'BERTH', 'berth_id' => $option->berth_id, ...$times]);
    PlanComponent::factory()->create([
        'operational_plan_id' => $plan->id, 'component_type' => 'PILOT', 'berth_id' => null, 'planned_start' => "{$day} 08:00:00", 'planned_end' => "{$day} 09:30:00",
    ]);

    return $plan->refresh();
}

/**
 * @return list<int>
 */
function listedPlanIds(string $query = ''): array
{
    return array_column(test()->getJson('/api/v1/operational-plans'.$query)->assertOk()->json('data'), 'id');
}

it('lists the last confirmed first, with the request, vessel, terminal, berth and planned time', function () {
    $older = listedPlan($this->north, $this->aurora, '2027-03-12', '2027-03-01 10:00:00');
    $newer = listedPlan($this->south, $this->trader, '2027-03-10', '2027-03-02 10:00:00');
    $berth = $newer->berthComponent->berth;

    $response = $this->actingAs($this->staff, 'web')->getJson('/api/v1/operational-plans')->assertOk()
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 2])
        ->assertJsonPath('data.1.id', $older->id);

    expect($response->json('data.0'))->toBe([
        'id' => $newer->id,
        'version' => VersionToken::of($newer),
        'status' => 'CONFIRMED',
        'berthing_request' => ['id' => $newer->berthing_request_id, 'status' => 'PLAN_CONFIRMED', 'carrier_voyage_number' => '041E'],
        'vessel' => ['id' => $this->trader->id, 'imo_number' => '9074729', 'name' => 'Nile Trader'],
        'terminal' => ['id' => $this->south->id, 'code' => 'SOUTH', 'name' => 'South Terminal'],
        'berth' => ['id' => $berth->id, 'code' => $berth->code, 'name' => $berth->name],
        'planned_start' => '2027-03-10T08:00:00.000000Z',
        'planned_end' => '2027-03-10T16:00:00.000000Z',
        'confirmed_by' => ['id' => $this->staff->id, 'name' => $this->staff->name],
        'confirmed_at' => '2027-03-02T10:00:00.000000Z',
    ]);
});

it('filters by status, terminal, vessel, text and period, alone and together', function () {
    $a = listedPlan($this->north, $this->aurora, '2027-03-10', '2027-03-01 10:00:00');
    $b = listedPlan($this->north, $this->trader, '2027-03-11', '2027-03-02 10:00:00', ['status' => OperationalPlanStatus::Completed]);
    $c = listedPlan($this->south, $this->aurora, '2027-03-12', '2027-03-03 10:00:00', ['status' => OperationalPlanStatus::Cancelled]);

    $this->actingAs($this->staff, 'web');

    expect(listedPlanIds('?status=COMPLETED'))->toBe([$b->id])
        ->and(listedPlanIds("?terminal_id={$this->north->id}"))->toBe([$b->id, $a->id])
        ->and(listedPlanIds("?vessel_id={$this->aurora->id}"))->toBe([$c->id, $a->id])
        ->and(listedPlanIds('?q=trader'))->toBe([$b->id])
        ->and(listedPlanIds('?q=98394'))->toBe([$c->id, $a->id])
        ->and(listedPlanIds('?q=%25'))->toBe([])
        ->and(listedPlanIds("?status=CONFIRMED&terminal_id={$this->north->id}&vessel_id={$this->aurora->id}"))->toBe([$a->id])
        ->and(listedPlanIds('?per_page=1&page=2'))->toBe([$b->id]);
});

it('keeps the plans whose time at the berth touches the period, both ends included', function () {
    $a = listedPlan($this->north, $this->aurora, '2027-03-10', '2027-03-01 10:00:00');
    $b = listedPlan($this->north, $this->trader, '2027-03-11', '2027-03-02 10:00:00');

    $this->actingAs($this->staff, 'web');

    expect(listedPlanIds('?planned_from=2027-03-10T16:00:00Z'))->toBe([$b->id, $a->id])
        ->and(listedPlanIds('?planned_from=2027-03-10T16:00:01Z'))->toBe([$b->id])
        ->and(listedPlanIds('?planned_to=2027-03-10T08:00:00Z'))->toBe([$a->id])
        ->and(listedPlanIds('?planned_to='.urlencode('2027-03-10T09:59:59+02:00')))->toBe([])
        ->and(listedPlanIds('?planned_from=2027-03-10T10:00:00Z&planned_to=2027-03-10T11:00:00Z'))->toBe([$a->id]);
});

it('shows the newest berth component when a plan has more than one', function () {
    $plan = listedPlan($this->north, $this->aurora, '2027-03-10', '2027-03-01 10:00:00');
    $plan->berthComponent->update(['reservation_state' => 'RELEASED']);
    $berth = Berth::factory()->create();
    PlanComponent::factory()->create([
        'operational_plan_id' => $plan->id, 'component_type' => 'BERTH', 'berth_id' => $berth->id, 'planned_start' => '2027-03-14 08:00:00', 'planned_end' => '2027-03-14 16:00:00',
    ]);

    $this->actingAs($this->staff, 'web')->getJson('/api/v1/operational-plans')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.berth.id', $berth->id)
        ->assertJsonPath('data.0.planned_start', '2027-03-14T08:00:00.000000Z');

    expect(listedPlanIds('?planned_to=2027-03-11T00:00:00Z'))->toBe([]);
});

it('refuses a bad filter with 422', function (string $query, string $field) {
    $this->actingAs($this->staff, 'web')->getJson('/api/v1/operational-plans'.$query)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['errors' => [$field]]);
})->with([
    'status' => ['?status=RUNNING', 'status'],
    'time without a zone' => ['?planned_from=2027-03-10T08:00:00', 'planned_from'],
    'period backwards' => ['?planned_from=2027-03-11T00:00:00Z&planned_to=2027-03-10T00:00:00Z', 'planned_to'],
    'page size' => ['?per_page=101', 'per_page'],
]);

it('shows a terminal role only the plans of its terminal, and refuses another terminal with 403', function (Role $role) {
    $own = listedPlan($this->north, $this->aurora, '2027-03-10', '2027-03-01 10:00:00');
    listedPlan($this->south, $this->trader, '2027-03-11', '2027-03-02 10:00:00');
    $unit = OrganizationUnit::factory()->create(['terminal_id' => $this->north->id]);

    $this->actingAs(makeUserWithRole($role, unit: $unit), 'web');

    expect(listedPlanIds())->toBe([$own->id])
        ->and(listedPlanIds("?terminal_id={$this->north->id}"))->toBe([$own->id]);
    $this->getJson("/api/v1/operational-plans?terminal_id={$this->south->id}")->assertForbidden();
})->with([Role::TerminalAdmin, Role::TerminalOfficer]);

it('is read by the office roles and refused to field roles and guests', function (Role $role, int $status) {
    $this->getJson('/api/v1/operational-plans')->assertUnauthorized();
    $this->actingAs(makeUserWithRole($role), 'web')->getJson('/api/v1/operational-plans')->assertStatus($status);
})->with([
    'Port GM' => [Role::PortGm, 200],
    'Port Staff' => [Role::PortStaff, 200],
    'Tug Officer' => [Role::TugOfficer, 200],
    'Marine Pilot (field role)' => [Role::MarinePilot, 403],
]);

it('reads a page with the same number of queries whatever its size', function () {
    $count = function (): int {
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries++;
        });
        $this->getJson('/api/v1/operational-plans')->assertOk();

        return $queries;
    };

    $this->actingAs($this->staff, 'web');
    listedPlan($this->north, $this->aurora, '2027-03-10', '2027-03-01 10:00:00');
    // The first request of a signed-in user also loads the role, which is then kept on the same user instance.
    $count();
    $one = $count();

    foreach (range(1, 4) as $day) {
        listedPlan($this->south, Vessel::factory()->create(), "2027-04-0{$day}", "2027-03-0{$day} 11:00:00");
    }

    expect($count())->toBe($one);
});
