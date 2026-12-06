<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestCargo;
use App\Modules\MasterData\Models\CargoType;
use App\Modules\MasterData\Models\ExternalSystem;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\TerminalCargoType;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\PortSettingsSeeder;
use Illuminate\Support\Facades\DB;

/*
 * P3-G3 edit (FR-BR-05, FR-BR-06): a partial update before preliminary approval, the creation rules applied to the
 * result, the cargo list replaced (and moved with the terminal), the vessel never changed, 409 afterwards.
 * Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->travelTo('2026-12-01T08:00:00Z');
    $this->seed(PortSettingsSeeder::class);
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->egmsw = ExternalSystem::factory()->create(['code' => 'EGMSW']);
    $bulk = VesselType::factory()->create(['code' => 'BULK_CARRIER']);
    $this->vessel = Vessel::factory()->create(['vessel_type_id' => $bulk->id, 'max_draft' => 12]);
    $this->north = Terminal::factory()->create(['is_active' => true]);
    $this->south = Terminal::factory()->create(['is_active' => true]);
    $this->grain = CargoType::factory()->create();
    $this->coal = CargoType::factory()->create();

    foreach ([[$this->north, $this->grain], [$this->north, $this->coal], [$this->south, $this->grain]] as [$terminal, $cargo]) {
        TerminalCargoType::factory()->create(['terminal_id' => $terminal->id, 'cargo_type_id' => $cargo->id]);
    }

    $this->request = editableRequest($this);
    // The version is the time of the last write: an edit happens later than the creation.
    $this->travel(1)->minutes();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A request at the north terminal with one grain line.
 *
 * @param  array<string, mixed>  $attributes
 */
function editableRequest(mixed $test, array $attributes = []): BerthingRequest
{
    $request = BerthingRequest::factory()->create([
        'vessel_id' => $test->vessel->id,
        'requested_terminal_id' => $test->north->id,
        'submitted_by' => $test->staff->id,
        'requested_eta' => '2026-12-10 08:00:00',
        'arrival_draft' => 10,
        ...$attributes,
    ]);
    $request->berthingRequestCargos()->create([
        'terminal_id' => $request->requested_terminal_id, 'cargo_type_id' => $test->grain->id,
        'operation' => 'LOAD', 'quantity' => 1000, 'quantity_unit' => 'TONNES',
    ]);

    return $request->fresh();
}

/**
 * @param  array<string, mixed>  $changes
 */
function editRequest(mixed $test, array $changes, ?BerthingRequest $request = null): mixed
{
    $request ??= $test->request;

    return $test->actingAs($test->staff, 'web')
        ->putJson("/api/v1/berthing-requests/{$request->id}", [...$changes, 'version' => VersionToken::of($request->fresh())]);
}

function editedGrainLine(mixed $test, float $quantity = 1000, string $operation = 'LOAD'): array
{
    return ['cargo_type_id' => $test->grain->id, 'operation' => $operation, 'quantity' => $quantity, 'quantity_unit' => 'TONNES'];
}

it('changes only the fields sent and audits them', function () {
    $response = editRequest($this, ['arrival_draft' => 11.5, 'next_port' => 'EGALY'])
        ->assertOk()
        ->assertJsonPath('arrival_draft', 11.5)
        ->assertJsonPath('next_port', 'EGALY')
        ->assertJsonPath('requested_terminal_id', $this->north->id)
        ->assertJsonPath('status', 'SUBMITTED')
        ->assertJsonPath('cargo.0.quantity', 1000);

    $row = AuditLog::query()->where('action', AuditLogAction::Update)->sole();

    expect($response->json('version'))->not->toBe(VersionToken::of($this->request))
        ->and($row->entity_id)->toBe($this->request->id)
        ->and($row->after_state['next_port'])->toBe('EGALY');
});

it('writes nothing when nothing changes', function () {
    editRequest($this, ['arrival_draft' => 10, 'requested_eta' => '2026-12-10T08:00:00Z', 'cargo' => [editedGrainLine($this)]])
        ->assertOk()
        ->assertJsonPath('version', VersionToken::of($this->request));

    expect(AuditLog::query()->count())->toBe(0);
});

it('replaces the cargo list, moves the version and audits the old and new lines', function () {
    $response = editRequest($this, ['cargo' => [editedGrainLine($this, 2000), editedGrainLine($this, 300, 'DISCHARGE')]])
        ->assertOk()
        ->assertJsonCount(2, 'cargo');

    $row = AuditLog::query()->where('action', AuditLogAction::Update)->sole();

    expect($response->json('version'))->not->toBe(VersionToken::of($this->request))
        ->and($row->before_state['cargo'])->toHaveCount(1)
        ->and($row->after_state['cargo'])->toHaveCount(2);
});

it('moves the cargo lines with the terminal', function () {
    editRequest($this, ['requested_terminal_id' => $this->south->id])->assertOk()->assertJsonPath('requested_terminal.id', $this->south->id);

    expect(BerthingRequestCargo::query()->where('berthing_request_id', $this->request->id)->pluck('terminal_id')->all())->toBe([$this->south->id]);
});

it('applies the creation rules to the result and changes nothing when one fails', function (Closure $changes, string $field) {
    $this->south->update(['is_active' => false]);

    editRequest($this, $changes($this))->assertUnprocessable()->assertJsonStructure(['errors' => [$field]]);

    expect($this->request->fresh()->getAttributes())->toBe($this->request->getAttributes())
        ->and(BerthingRequestCargo::query()->where('berthing_request_id', $this->request->id)->count())->toBe(1);
})->with([
    'draught deeper than the vessel' => [fn () => ['arrival_draft' => 12.5], 'arrival_draft'],
    'an inactive terminal' => [fn ($test) => ['requested_terminal_id' => $test->south->id], 'requested_terminal_id'],
    'no cargo for a bulk carrier' => [fn () => ['cargo' => []], 'cargo'],
    'a cargo type the terminal does not handle' => [fn ($test) => ['cargo' => [[...editedGrainLine($test), 'cargo_type_id' => CargoType::factory()->create()->id]]], 'cargo.0.cargo_type_id'],
    'the same cargo line twice' => [fn ($test) => ['cargo' => [editedGrainLine($test), editedGrainLine($test, 5)]], 'cargo.1.cargo_type_id'],
    'a loading count for a bulk carrier' => [fn () => ['loading_container_count' => 4], 'loading_container_count'],
    'a new arrival time in the past' => [fn () => ['requested_eta' => '2026-11-01T08:00:00Z'], 'requested_eta'],
    'a naive arrival time' => [fn () => ['requested_eta' => '2026-12-10T08:00:00'], 'requested_eta'],
    'an empty draught' => [fn () => ['arrival_draft' => null], 'arrival_draft'],
    'the vessel' => [fn ($test) => ['vessel_id' => $test->vessel->id], 'vessel_id'],
    'a vessel block' => [fn () => ['vessel' => ['name' => 'Other']], 'vessel'],
    'the status' => [fn () => ['status' => 'PRELIMINARY_APPROVED'], 'status'],
]);

it('accepts another change while the stored arrival time has already passed', function () {
    $this->travelTo('2026-12-20T08:00:00Z');

    editRequest($this, ['next_port' => 'EGALY', 'requested_eta' => '2026-12-10T08:00:00Z'])->assertOk();
});

it('refuses an arrival time inside the window of another open request of the vessel', function () {
    editableRequest($this, ['requested_eta' => '2026-12-20 08:00:00']);

    editRequest($this, ['requested_eta' => '2026-12-19T08:00:00Z'])->assertConflict()->assertJsonPath('code', 'CONFLICT');
    editRequest($this, ['requested_eta' => '2026-12-12T08:00:00Z'])->assertOk();

    expect(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->count())->toBe(1);
});

it('changes the carrier voyage number in upper case unless another open request of the vessel holds it (DEC-64)', function () {
    editableRequest($this, ['requested_eta' => '2027-03-01 08:00:00', 'carrier_voyage_number' => '012E']);
    $closed = editableRequest($this, ['requested_eta' => '2027-04-01 08:00:00', 'carrier_voyage_number' => '013E', 'status' => BerthingRequestStatus::Cancelled]);

    editRequest($this, ['carrier_voyage_number' => '012e'])
        ->assertConflict()
        ->assertJsonPath('detail', __('errors.berthing_requests.voyage_taken'));
    editRequest($this, ['carrier_voyage_number' => '013e'])->assertOk()->assertJsonPath('carrier_voyage_number', '013E');
    editRequest($this, ['carrier_voyage_number' => str_repeat('1', 18)])->assertUnprocessable()->assertJsonStructure(['errors' => ['carrier_voyage_number']]);
    editRequest($this, ['carrier_voyage_number' => null])->assertUnprocessable()->assertJsonStructure(['errors' => ['carrier_voyage_number']]);

    $row = AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->sole();

    expect($row->after_state)->toMatchArray(['status' => 409, 'reason' => 'voyage_taken'])
        ->and($closed->fresh()->carrier_voyage_number)->toBe('013E');
});

it('sets, keeps and clears the trip number, which no other request may hold', function () {
    editableRequest($this, ['requested_eta' => '2027-03-01 08:00:00', 'external_system_id' => $this->egmsw->id, 'external_reference' => 'TRIP-1']);

    editRequest($this, ['egmsw_trip_number' => 'TRIP-1'])->assertUnprocessable()->assertJsonStructure(['errors' => ['egmsw_trip_number']]);
    editRequest($this, ['egmsw_trip_number' => 'TRIP-2'])->assertOk()->assertJsonPath('egmsw_trip_number', 'TRIP-2');
    editRequest($this, ['egmsw_trip_number' => 'TRIP-2'])->assertOk();
    editRequest($this, ['egmsw_trip_number' => null])->assertOk()->assertJsonPath('egmsw_trip_number', null);

    expect($this->request->fresh()->external_system_id)->toBeNull();
});

it('edits a request returned for revision', function () {
    $returned = editableRequest($this, ['requested_eta' => '2027-04-01 08:00:00', 'status' => BerthingRequestStatus::NeedsRevision]);

    editRequest($this, ['next_port' => 'EGALY'], $returned)->assertOk()->assertJsonPath('status', 'NEEDS_REVISION');
});

it('answers 409 after preliminary approval and in any later or final status', function (BerthingRequestStatus $status) {
    $approved = editableRequest($this, ['requested_eta' => '2027-05-01 08:00:00', 'status' => $status]);

    editRequest($this, ['next_port' => 'EGALY'], $approved)->assertConflict()->assertJsonPath('code', 'CONFLICT');

    expect($approved->fresh()->next_port)->toBeNull();
})->with([
    BerthingRequestStatus::PreliminaryApproved,
    BerthingRequestStatus::CustomsApproved,
    BerthingRequestStatus::PlanConfirmed,
    BerthingRequestStatus::Completed,
    BerthingRequestStatus::Rejected,
    BerthingRequestStatus::Cancelled,
]);

it('refuses a stale version and every role but Port Authority Staff', function () {
    $url = "/api/v1/berthing-requests/{$this->request->id}";

    $this->putJson($url, ['next_port' => 'EGALY', 'version' => VersionToken::of($this->request)])->assertUnauthorized();
    $this->actingAs(makeUserWithRole(Role::PortGm), 'web')
        ->putJson($url, ['next_port' => 'EGALY', 'version' => VersionToken::of($this->request)])
        ->assertForbidden();
    $this->actingAs($this->staff, 'web')
        ->putJson($url, ['next_port' => 'EGALY', 'version' => '2000-01-01T00:00:00.000000Z'])
        ->assertConflict()
        ->assertJsonPath('code', 'VERSION_CONFLICT');

    expect($this->request->fresh()->next_port)->toBeNull();
});
