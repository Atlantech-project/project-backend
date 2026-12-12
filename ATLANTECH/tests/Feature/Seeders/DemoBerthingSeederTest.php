<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Shared\Support\VersionToken;
use Database\Seeders\DemoBerthingSeeder;
use Database\Seeders\DemoPeopleSeeder;
use Database\Seeders\DemoPortSeeder;
use Illuminate\Support\Facades\DB;

/*
 * BE-DS1 demo berthing requests and BAPLIE manifest: one request per office status, histories that walk the path, the
 * manifest gate shown on the approved request, and a second run that adds nothing. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['seeding.demo_user_password' => null, 'sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([DemoPortSeeder::class, DemoPeopleSeeder::class, DemoBerthingSeeder::class]);
    // The demo users must change their password before any call, so the API is read by a test user.
    $this->staff = makeUserWithRole(Role::PortStaff);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function demoRequest(string $voyage): BerthingRequest
{
    return BerthingRequest::query()->where('carrier_voyage_number', $voyage)->sole();
}

it('seeds one request per office status, each with the history of its path', function () {
    expect(BerthingRequest::query()->pluck('status', 'carrier_voyage_number')->map->value->all())->toEqual([
        '041E' => 'SUBMITTED',
        '18N' => 'NEEDS_REVISION',
        '112W' => 'PRELIMINARY_APPROVED',
        '07S' => 'CUSTOMS_APPROVED',
    ]);

    $history = DB::table('berthing_request_status_histories')->where('berthing_request_id', demoRequest('07S')->id)->orderBy('id')->get();

    expect($history->pluck('to_status')->all())->toBe(['SUBMITTED', 'PRELIMINARY_APPROVED', 'CUSTOMS_APPROVED'])
        ->and($history->first()->from_status)->toBeNull()
        ->and(DB::table('berthing_request_status_histories')->where('to_status', 'NEEDS_REVISION')->value('note'))->not->toBeNull();
});

it('shows the seeded requests and the manifest through the API', function () {
    $this->actingAs($this->staff, 'web')->getJson('/api/v1/berthing-requests')
        ->assertOk()
        ->assertJsonPath('meta.total', 4);

    $approved = demoRequest('112W');
    $file = BaplieFile::query()->where('berthing_request_id', $approved->id)->sole();

    $this->getJson("/api/v1/baplie-files/{$file->id}")
        ->assertOk()
        ->assertJsonPath('status', 'ACTIVE')
        ->assertJsonPath('parse_status', 'PARSED')
        ->assertJsonPath('latest_parse_run.container_count', 6);

    $this->getJson("/api/v1/berthing-requests/{$approved->id}/containers")->assertOk()->assertJsonPath('meta.total', 6);
    $this->getJson("/api/v1/berthing-requests/{$approved->id}/containers?full_empty=MISSING")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.container_number', 'CAIU5678902');
});

it('lets the manifest gate refuse the customs approval of the approved request', function () {
    $approved = demoRequest('112W');

    $this->actingAs($this->staff, 'web')
        ->postJson("/api/v1/berthing-requests/{$approved->id}/customs-approval", ['version' => VersionToken::of($approved)])
        ->assertUnprocessable()
        ->assertJsonPath('errors.manifest', ['errors.berthing_requests.manifest_incomplete']);
});

it('adds nothing on a second run', function () {
    $counts = fn () => collect(['vessels', 'berthing_requests', 'berthing_request_status_histories', 'berthing_request_cargos', 'baplie_files', 'baplie_parse_runs', 'containers', 'container_manifest_entries'])
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
    $before = $counts();

    $this->seed(DemoBerthingSeeder::class);

    expect($counts())->toBe($before)
        ->and($before['berthing_request_cargos'])->toBe(1)
        ->and($before['container_manifest_entries'])->toBe(6);
});
