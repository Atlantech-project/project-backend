<?php

use App\Modules\Access\Enums\Role;
use App\Modules\MasterData\Models\CargoType;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\TerminalCargoType;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;
use Illuminate\Support\Facades\DB;

/*
 * BE-LK1 look-ups of the P-35 berthing request form: the vessel types, the cargo types with the terminals that handle
 * them, and the stored vessels by IMO number or text. Pages in the CT-01 shape, `port-state.read`. Rolled back after
 * each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->staff = makeUserWithRole(Role::PortStaff);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

it('lists the vessel types by code', function () {
    VesselType::factory()->create(['code' => 'TANKER', 'name' => 'Tanker']);
    $container = VesselType::factory()->create(['code' => 'CONTAINER', 'name' => 'Container ship']);

    $this->actingAs($this->staff, 'web')->getJson('/api/v1/vessel-types?per_page=100')
        ->assertOk()
        ->assertJsonPath('data.0', ['id' => $container->id, 'code' => 'CONTAINER', 'name' => 'Container ship'])
        ->assertJsonPath('data.1.code', 'TANKER')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.per_page', 100);
});

it('lists the cargo types with the terminals that handle each', function () {
    $dryBulk = CargoType::factory()->create(['code' => 'DRY_BULK', 'name' => 'Dry bulk', 'category' => 'DRY_BULK', 'imdg_class' => null]);
    $lng = CargoType::factory()->create(['code' => 'LNG', 'name' => 'Liquefied natural gas', 'category' => 'GAS', 'imdg_class' => null]);
    [$first, $second] = Terminal::factory()->count(2)->create();
    TerminalCargoType::factory()->create(['terminal_id' => $second->id, 'cargo_type_id' => $dryBulk->id]);
    TerminalCargoType::factory()->create(['terminal_id' => $first->id, 'cargo_type_id' => $dryBulk->id]);

    $this->actingAs($this->staff, 'web')->getJson('/api/v1/cargo-types')
        ->assertOk()
        ->assertJsonPath('data.0', [
            'id' => $dryBulk->id,
            'code' => 'DRY_BULK',
            'name' => 'Dry bulk',
            'category' => 'DRY_BULK',
            'imdg_class' => null,
            'is_dangerous' => false,
            'terminal_ids' => [$first->id, $second->id],
        ])
        ->assertJsonPath('data.1.id', $lng->id)
        ->assertJsonPath('data.1.terminal_ids', []);
});

it('lists only the cargo types a terminal handles, and marks the dangerous ones', function () {
    DB::table('imdg_classes')->insertOrIgnore(['code' => '2.1', 'name' => 'Flammable gas']);
    $lng = CargoType::factory()->create(['code' => 'LNG', 'category' => 'GAS', 'imdg_class' => '2.1']);
    $general = CargoType::factory()->create(['code' => 'GENERAL', 'imdg_class' => null]);
    [$gas, $other] = Terminal::factory()->count(2)->create();
    TerminalCargoType::factory()->create(['terminal_id' => $gas->id, 'cargo_type_id' => $lng->id]);
    TerminalCargoType::factory()->create(['terminal_id' => $other->id, 'cargo_type_id' => $general->id]);

    $this->actingAs($this->staff, 'web')->getJson("/api/v1/cargo-types?terminal_id={$gas->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', 'LNG')
        ->assertJsonPath('data.0.is_dangerous', true)
        ->assertJsonPath('data.0.terminal_ids', [$gas->id]);

    $this->getJson('/api/v1/cargo-types?terminal_id=999999')
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['terminal_id']]);
});

it('finds a stored vessel by its IMO number', function () {
    $aurora = Vessel::factory()->create(['imo_number' => '9839430', 'name' => 'MSC Aurora']);
    Vessel::factory()->create(['imo_number' => '9312341', 'name' => 'Nile Star']);

    $this->actingAs($this->staff, 'web')->getJson('/api/v1/vessels?imo_number=9839430')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $aurora->id)
        ->assertJsonPath('data.0.name', 'MSC Aurora')
        ->assertJsonPath('data.0.vessel_type.id', $aurora->vessel_type_id)
        ->assertJsonStructure(['data' => [['loa', 'beam', 'max_draft', 'call_sign', 'version']], 'meta' => ['total']]);

    $this->getJson('/api/v1/vessels?imo_number=9074729')->assertOk()->assertJsonCount(0, 'data');
});

it('searches by the start of the IMO number or part of the name or call sign, ordered by name', function () {
    Vessel::factory()->create(['imo_number' => '9839430', 'name' => 'MSC Aurora', 'call_sign' => '3FAB7']);
    Vessel::factory()->create(['imo_number' => '9312341', 'name' => 'Nile Star', 'call_sign' => 'SUAB1']);
    Vessel::factory()->create(['imo_number' => '9074729', 'name' => 'Delta Aurora', 'call_sign' => 'V7XY2']);

    $names = fn (string $q) => $this->actingAs($this->staff, 'web')->getJson('/api/v1/vessels?q='.urlencode($q))
        ->assertOk()->json('data.*.name');

    expect($names('aurora'))->toBe(['Delta Aurora', 'MSC Aurora'])
        ->and($names('931'))->toBe(['Nile Star'])
        ->and($names('430'))->toBe([])
        ->and($names('suab'))->toBe(['Nile Star'])
        ->and($names('%'))->toBe([]);
});

it('refuses a malformed IMO number, an empty search and a page over 100', function (string $query, string $field) {
    $this->actingAs($this->staff, 'web')->getJson("/api/v1/vessels?{$query}")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['errors' => [$field]]);
})->with([
    'letters' => ['imo_number=IMO9839430', 'imo_number'],
    'six digits' => ['imo_number=983943', 'imo_number'],
    'empty q' => ['q=', 'q'],
    'page size' => ['per_page=101', 'per_page'],
]);

it('is open to every holder of port-state.read', function (string $path) {
    $this->actingAs(makeUserWithRole(Role::TerminalOfficer), 'web')->getJson($path)->assertOk();
})->with(['/api/v1/vessel-types', '/api/v1/cargo-types', '/api/v1/vessels']);

it('refuses a role without port-state.read and a guest', function (string $path) {
    $this->actingAs(makeUserWithRole(Role::MarinePilot), 'web')->getJson($path)->assertForbidden();
    auth()->forgetGuards();
    $this->getJson($path)->assertUnauthorized();
})->with(['/api/v1/vessel-types', '/api/v1/cargo-types', '/api/v1/vessels']);
