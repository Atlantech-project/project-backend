<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Environment\Models\TideConstituent;
use App\Modules\Environment\Models\TideConstituentSet;
use App\Modules\MasterData\Enums\FacilityStatus;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\NavigationChannel;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;

/*
 * P2-F5 tide set activation (AIBD-040, DEC-38 option 1: the Marine Safety Officer on P-59): one active set, whose datum
 * equals every active channel's and every berth's. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->mso = makeUserWithRole(Role::MarineSafetyOfficer);
    NavigationChannel::query()->update(['is_active' => false]);
    Berth::query()->update(['depth_datum' => 'LAT']);
    TideConstituentSet::query()->update(['is_active' => false]);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function tideSet(string $datum = 'LAT', int $constituents = 2, bool $active = false): TideConstituentSet
{
    $set = TideConstituentSet::factory()->create(['datum_reference' => $datum, 'is_active' => $active]);

    for ($index = 1; $index <= $constituents; $index++) {
        TideConstituent::factory()->create(['constituent_set_id' => $set->id, 'constituent_code' => "C{$index}"]);
    }

    return $set->refresh();
}

it('activates a set whose datum matches, deactivates the old one, and audits both', function () {
    NavigationChannel::factory()->create(['depth_datum' => 'LAT', 'is_active' => true]);
    Berth::factory()->create(['depth_datum' => 'LAT']);
    $old = tideSet(active: true);
    $new = tideSet();

    $this->actingAs($this->mso, 'web')->postJson("/api/v1/tide-constituent-sets/{$new->id}/activate")
        ->assertOk()
        ->assertJsonPath('is_active', true)
        ->assertJsonPath('constituents_count', 2);

    expect($old->fresh()->is_active)->toBeFalse()
        ->and(TideConstituentSet::query()->where('is_active', true)->pluck('id')->all())->toBe([$new->id])
        ->and(AuditLog::query()->where('action', AuditLogAction::Update)->where('entity_type', 'tide_constituent_sets')->pluck('entity_id')->sort()->values()->all())
        ->toBe(collect([$old->id, $new->id])->sort()->values()->all());
});

it('treats activating the active set as a no-op', function () {
    $set = tideSet(active: true);

    $this->actingAs($this->mso, 'web')->postJson("/api/v1/tide-constituent-sets/{$set->id}/activate")->assertOk();

    expect(AuditLog::query()->where('entity_type', 'tide_constituent_sets')->count())->toBe(0);
});

it('refuses a datum mismatch with 422, changing nothing and writing no audit row', function (string $where) {
    if ($where === 'channel') {
        NavigationChannel::factory()->create(['depth_datum' => 'MSL', 'is_active' => true]);
    } else {
        Berth::factory()->create(['depth_datum' => 'MSL', 'status' => FacilityStatus::Inactive]);
    }
    $old = tideSet(active: true);
    $new = tideSet();

    $this->actingAs($this->mso, 'web')->postJson("/api/v1/tide-constituent-sets/{$new->id}/activate")
        ->assertUnprocessable()->assertJsonPath('errors.datum_reference.0', 'errors.tide_sets.datum_mismatch');

    expect($old->fresh()->is_active)->toBeTrue()
        ->and($new->fresh()->is_active)->toBeFalse()
        ->and(AuditLog::query()->where('entity_type', 'tide_constituent_sets')->count())->toBe(0);
})->with(['channel', 'inactive berth']);

it('ignores an inactive channel with another datum, and allows a port with no channel', function () {
    NavigationChannel::factory()->create(['depth_datum' => 'MSL', 'is_active' => false]);
    $set = tideSet();

    $this->actingAs($this->mso, 'web')->postJson("/api/v1/tide-constituent-sets/{$set->id}/activate")->assertOk();
});

it('refuses a set with no constituents with 422', function () {
    $set = tideSet(constituents: 0);

    $this->actingAs($this->mso, 'web')->postJson("/api/v1/tide-constituent-sets/{$set->id}/activate")
        ->assertUnprocessable()->assertJsonPath('errors.datum_reference.0', 'errors.tide_sets.empty');
});

it('lists the sets with their constituent count to office roles', function () {
    $set = tideSet(constituents: 3);

    $this->actingAs(makeUserWithRole(Role::PortStaff), 'web')->getJson('/api/v1/tide-constituent-sets?per_page=100')
        ->assertOk()->assertJsonFragment(['id' => $set->id, 'constituents_count' => 3]);
});

it('lets only the Marine Safety Officer activate', function (Role $role) {
    $set = tideSet();

    $this->actingAs(makeUserWithRole($role), 'web')->postJson("/api/v1/tide-constituent-sets/{$set->id}/activate")->assertForbidden();
})->with([Role::PortGm, Role::PortStaff]);
