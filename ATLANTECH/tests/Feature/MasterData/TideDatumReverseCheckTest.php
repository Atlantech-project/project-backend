<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Environment\Models\TideConstituentSet;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\NavigationChannel;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * P2-F5 reverse datum check (lead, 2026-12-02): while a tide set is active, a berth and an active channel keep its
 * datum. With no active set only the P2-F1 / P2-F2 checks apply. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    NavigationChannel::query()->update(['is_active' => false]);
    Berth::query()->update(['depth_datum' => 'LAT']);
    TideConstituentSet::query()->update(['is_active' => false]);
    $this->admin = makeUserWithRole(Role::PortGm);
    $this->terminal = Terminal::factory()->create(['is_active' => true]);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function tideCheckBerthBody(Terminal $terminal, string $datum): array
{
    return ['code' => 'B-'.strtoupper(Str::random(6)), 'length' => 300, 'water_depth' => 14, 'depth_datum' => $datum, 'max_vessel_loa' => 280, 'terminal_ids' => [$terminal->id]];
}

it('refuses a berth with another datum than the active set, on create and update', function () {
    TideConstituentSet::factory()->create(['datum_reference' => 'LAT', 'is_active' => true]);
    $berth = Berth::factory()->create(['depth_datum' => 'LAT']);
    $berth->terminals()->attach($this->terminal->id);

    $this->actingAs($this->admin, 'web');
    $this->postJson('/api/v1/berths', tideCheckBerthBody($this->terminal, 'MSL'))
        ->assertUnprocessable()->assertJsonPath('errors.depth_datum.0', 'errors.berths.tide_datum_mismatch');
    $this->putJson("/api/v1/berths/{$berth->id}", ['depth_datum' => 'MSL', 'version' => VersionToken::of($berth->fresh())])
        ->assertUnprocessable()->assertJsonPath('errors.depth_datum.0', 'errors.berths.tide_datum_mismatch');
    $this->postJson('/api/v1/berths', tideCheckBerthBody($this->terminal, 'LAT'))->assertCreated();
});

it('compares the datum the same way as the activation does (column collation)', function () {
    TideConstituentSet::factory()->create(['datum_reference' => 'LAT', 'is_active' => true]);

    $this->actingAs($this->admin, 'web')->postJson('/api/v1/berths', tideCheckBerthBody($this->terminal, 'lat'))->assertCreated();
});

it('accepts any berth datum when no set is active', function () {
    TideConstituentSet::factory()->create(['datum_reference' => 'LAT', 'is_active' => false]);

    $this->actingAs($this->admin, 'web')->postJson('/api/v1/berths', tideCheckBerthBody($this->terminal, 'LAT'))->assertCreated();
});

it('refuses an active channel with another datum than the active set, on create, edit and activation', function () {
    TideConstituentSet::factory()->create(['datum_reference' => 'LAT', 'is_active' => true]);
    $channel = NavigationChannel::factory()->create(['depth_datum' => 'MSL', 'is_active' => false]);
    $body = ['name' => 'CH-'.strtoupper(Str::random(6)), 'depth' => 15, 'depth_datum' => 'MSL', 'width' => 300, 'speed_limit_knots' => 8];

    $this->actingAs($this->admin, 'web');
    $this->postJson('/api/v1/navigation-channels', $body)
        ->assertUnprocessable()->assertJsonPath('errors.depth_datum.0', 'errors.navigation_channels.tide_datum_mismatch');
    $this->postJson("/api/v1/navigation-channels/{$channel->id}/activate", ['version' => VersionToken::of($channel)])
        ->assertUnprocessable()->assertJsonPath('errors.depth_datum.0', 'errors.navigation_channels.tide_datum_mismatch');

    $active = NavigationChannel::factory()->create(['depth_datum' => 'LAT', 'is_active' => true]);
    $this->putJson("/api/v1/navigation-channels/{$active->id}", ['depth_datum' => 'MSL', 'version' => VersionToken::of($active)])
        ->assertUnprocessable()->assertJsonPath('errors.depth_datum.0', 'errors.navigation_channels.tide_datum_mismatch');
});

it('does not compare an inactive channel with the active set', function () {
    TideConstituentSet::factory()->create(['datum_reference' => 'LAT', 'is_active' => true]);
    $channel = NavigationChannel::factory()->create(['depth_datum' => 'MSL', 'is_active' => false]);

    $this->actingAs($this->admin, 'web')->putJson("/api/v1/navigation-channels/{$channel->id}", ['name' => 'RENAMED', 'version' => VersionToken::of($channel)])
        ->assertOk();
});
