<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * P3-G4 `GET /berthing-requests` and `GET /berthing-requests/{id}` (P-34, P-36): every filter alone and together, the
 * order, the P-34 columns, the terminal scope (P2-F2 Q4, P2-D1 Q2), who reads, and a fixed number of queries.
 * Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);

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
 * @param  array<string, mixed>  $attributes
 */
function listedRequest(Terminal $terminal, Vessel $vessel, string $eta, string $createdAt, array $attributes = []): BerthingRequest
{
    $request = BerthingRequest::factory()->create([
        'requested_terminal_id' => $terminal->id,
        'vessel_id' => $vessel->id,
        'requested_eta' => $eta,
        ...$attributes,
    ]);
    DB::table('berthing_requests')->where('id', $request->id)->update(['created_at' => $createdAt]);

    return $request->fresh();
}

/**
 * @return list<int>
 */
function listedIds(string $query, mixed $test): array
{
    return array_column($test->getJson('/api/v1/berthing-requests'.$query)->assertOk()->json('data'), 'id');
}

it('lists newest first with the P-34 columns', function () {
    $older = listedRequest($this->north, $this->aurora, '2027-01-10 08:00:00', '2026-11-01 10:00:00');
    $newer = listedRequest($this->south, $this->trader, '2027-01-05 08:00:00', '2026-11-02 10:00:00');

    $response = $this->actingAs($this->staff, 'web')->getJson('/api/v1/berthing-requests')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $newer->id)
        ->assertJsonPath('data.1.id', $older->id);

    $first = $response->json('data.0');

    expect($first['vessel']['name'])->toBe('Nile Trader')
        ->and($first['requested_terminal'])->toBe(['id' => $this->south->id, 'code' => 'SOUTH', 'name' => 'South Terminal'])
        ->and($first['submitter']['id'])->toBe($newer->submitted_by)
        ->and($first['submitter'])->toHaveKey('name')
        ->and($first['status'])->toBe('SUBMITTED')
        ->and($first['created_at'])->toStartWith('2026-11-02T10:00:00')
        ->and($first['cargo'])->toBe([]);
});

it('filters by status, terminal, vessel, text and arrival window, alone and together', function () {
    $a = listedRequest($this->north, $this->aurora, '2027-01-10 08:00:00', '2026-11-01 10:00:00');
    $b = listedRequest($this->north, $this->trader, '2027-01-12 08:00:00', '2026-11-02 10:00:00', ['status' => BerthingRequestStatus::PreliminaryApproved]);
    $c = listedRequest($this->south, $this->aurora, '2027-02-01 08:00:00', '2026-11-03 10:00:00');

    $this->actingAs($this->staff, 'web');

    expect(listedIds('?status=PRELIMINARY_APPROVED', $this))->toBe([$b->id])
        ->and(listedIds("?terminal_id={$this->north->id}", $this))->toBe([$b->id, $a->id])
        ->and(listedIds("?vessel_id={$this->aurora->id}", $this))->toBe([$c->id, $a->id])
        ->and(listedIds('?q=98394', $this))->toBe([$c->id, $a->id])
        ->and(listedIds('?q=nile', $this))->toBe([$b->id])
        ->and(listedIds('?q=394', $this))->toBe([])
        ->and(listedIds('?eta_from=2027-01-12T08:00:00Z', $this))->toBe([$c->id, $b->id])
        ->and(listedIds('?eta_to=2027-01-12T08:00:00Z', $this))->toBe([$b->id, $a->id])
        ->and(listedIds('?eta_from=2027-01-12T10:00:00%2B02:00&eta_to=2027-01-12T10:00:00%2B02:00', $this))->toBe([$b->id])
        ->and(listedIds("?terminal_id={$this->north->id}&vessel_id={$this->aurora->id}&status=SUBMITTED", $this))->toBe([$a->id]);
});

it('filters by carrier voyage number, exact and in any case (DEC-64)', function () {
    $a = listedRequest($this->north, $this->aurora, '2027-01-10 08:00:00', '2026-11-01 10:00:00', ['carrier_voyage_number' => '012E']);
    listedRequest($this->north, $this->trader, '2027-01-12 08:00:00', '2026-11-02 10:00:00', ['carrier_voyage_number' => '012EX']);

    $this->actingAs($this->staff, 'web');

    expect(listedIds('?carrier_voyage_number=012e', $this))->toBe([$a->id])
        ->and(listedIds('?carrier_voyage_number=012', $this))->toBe([])
        ->and($this->getJson('/api/v1/berthing-requests')->json('data.1.carrier_voyage_number'))->toBe('012E');
});

it('takes the search text literally', function () {
    listedRequest($this->north, $this->aurora, '2027-01-10 08:00:00', '2026-11-01 10:00:00');

    $this->actingAs($this->staff, 'web');

    expect(listedIds('?q=%25', $this))->toBe([])
        ->and(listedIds('?q=_', $this))->toBe([]);
});

it('refuses invalid filters with 422', function (string $query, string $field) {
    $this->actingAs($this->staff, 'web')->getJson('/api/v1/berthing-requests'.$query)
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => [$field]]);
})->with([
    'unknown status' => ['?status=OPEN', 'status'],
    'terminal not a number' => ['?terminal_id=x', 'terminal_id'],
    'vessel zero' => ['?vessel_id=0', 'vessel_id'],
    'empty text' => ['?q=', 'q'],
    'long text' => ['?q='.str_repeat('a', 121), 'q'],
    'long voyage number' => ['?carrier_voyage_number='.str_repeat('1', 18), 'carrier_voyage_number'],
    'date without timezone' => ['?eta_from=2027-01-10T08:00:00', 'eta_from'],
    'not a date' => ['?eta_to=tomorrow', 'eta_to'],
    'window backwards' => ['?eta_from=2027-01-10T08:00:00Z&eta_to=2027-01-09T08:00:00Z', 'eta_to'],
    'page size too large' => ['?per_page=1000', 'per_page'],
]);

it('shows a terminal-scoped role only its own terminal', function () {
    $own = listedRequest($this->north, $this->aurora, '2027-01-10 08:00:00', '2026-11-01 10:00:00');
    $other = listedRequest($this->south, $this->trader, '2027-01-11 08:00:00', '2026-11-02 10:00:00');
    $unit = OrganizationUnit::factory()->create(['terminal_id' => $this->north->id]);
    $admin = makeUserWithRole(Role::TerminalAdmin, [], $unit);

    $this->actingAs($admin, 'web');

    expect(listedIds('', $this))->toBe([$own->id])
        ->and(listedIds("?terminal_id={$this->north->id}", $this))->toBe([$own->id]);

    $this->getJson("/api/v1/berthing-requests/{$own->id}")->assertOk();
    $this->getJson("/api/v1/berthing-requests?terminal_id={$this->south->id}")->assertForbidden();
    $this->getJson("/api/v1/berthing-requests/{$other->id}")->assertForbidden();

    expect(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->count())->toBe(2);
});

it('shows one request with its vessel, cargo, terminal and submitter', function () {
    $request = listedRequest($this->north, $this->aurora, '2027-01-10 08:00:00', '2026-11-01 10:00:00');

    $this->actingAs($this->staff, 'web')->getJson("/api/v1/berthing-requests/{$request->id}")
        ->assertOk()
        ->assertJsonPath('id', $request->id)
        ->assertJsonPath('vessel.imo_number', '9839430')
        ->assertJsonPath('requested_terminal.code', 'NORTH')
        ->assertJsonPath('submitter.id', $request->submitted_by)
        ->assertJsonPath('cargo', []);
});

it('lets every role with port-state.read list requests, and refuses the others', function (Role $role, int $status) {
    $this->actingAs(makeUserWithRole($role), 'web')->getJson('/api/v1/berthing-requests')->assertStatus($status);
})->with([
    'Port GM' => [Role::PortGm, 200],
    'Port Staff' => [Role::PortStaff, 200],
    'Pilotage Manager' => [Role::PilotageManager, 200],
    'Tug Officer' => [Role::TugOfficer, 200],
    'Marine Pilot (field role)' => [Role::MarinePilot, 403],
]);

it('answers 401 without a session and 404 for an unknown request', function () {
    $this->getJson('/api/v1/berthing-requests')->assertUnauthorized();
    $this->actingAs($this->staff, 'web')->getJson('/api/v1/berthing-requests/999999')->assertNotFound();
});

it('reads a page with the same number of queries whatever its size', function () {
    $count = function (): int {
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries++;
        });
        $this->getJson('/api/v1/berthing-requests')->assertOk();

        return $queries;
    };

    $this->actingAs($this->staff, 'web');
    listedRequest($this->north, $this->aurora, '2027-01-10 08:00:00', '2026-11-01 10:00:00');
    // The first request of a signed-in user also loads the role, which is then kept on the same user instance.
    $count();
    $one = $count();

    foreach (range(1, 5) as $day) {
        listedRequest($this->south, Vessel::factory()->create(), "2027-02-0{$day} 08:00:00", "2026-11-0{$day} 11:00:00");
    }

    expect($count())->toBe($one);
});
