<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Vessel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * P3-H2 (FR-BQ-02, DEC-64): an upload without `berthing_request_id` is linked to the one open request of the file's vessel
 * (IMO number, else call sign) whose carrier voyage number is one of the file's voyages. None or several is 422 on
 * `berthing_request_id` and nothing is stored. The ETA is not used. Rolled back after each test.
 */

const MATCH_IMO = '9811000';

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/', 'Accept' => 'application/json']);
    Storage::fake('baplie');
    AiJobPublisher::fake();

    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->vessel = Vessel::factory()->create(['imo_number' => MATCH_IMO, 'call_sign' => 'SUNT7']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A BAPLIE header: `TDT+20` with the voyage and the vessel identification, plus optional `RFF+VON` voyages.
 *
 * @param  list<string>  $references
 */
function matchFile(string $voyage, string $vesselId = MATCH_IMO.'::11', array $references = []): UploadedFile
{
    $rff = implode('', array_map(fn (string $value): string => "RFF+VON:{$value}'", $references));

    return UploadedFile::fake()->createWithContent('bay.edi', "UNB+UNOA:2+SENDER+RECEIVER+261201:0800+1'UNH+1+BAPLIE:D:95B:UN:SMDG22'TDT+20+{$voyage}+1++MSC:172:20+++{$vesselId}'{$rff}LOC+147+0010282'");
}

function uploadWithoutRequest(UploadedFile $file): TestResponse
{
    return test()->actingAs(test()->staff, 'web')->post('/api/v1/baplie-files', ['file' => $file]);
}

function openRequest(Vessel $vessel, string $voyage, BerthingRequestStatus $status = BerthingRequestStatus::Submitted): BerthingRequest
{
    return BerthingRequest::factory()->create(['vessel_id' => $vessel->id, 'carrier_voyage_number' => $voyage, 'status' => $status]);
}

function assertNothingStored(TestResponse $response, string $reason): void
{
    $response->assertUnprocessable()->assertJsonPath('errors.berthing_request_id', ['errors.baplie_files.'.$reason]);

    expect(BaplieFile::query()->count())->toBe(0)
        ->and(Storage::disk('baplie')->allFiles())->toBe([]);
}

it('links the file to the open request of the vessel with the same voyage', function () {
    openRequest($this->vessel, '034W');
    $match = openRequest($this->vessel, '035E');

    uploadWithoutRequest(matchFile('035e'))
        ->assertCreated()
        ->assertJsonPath('berthing_request_id', $match->id)
        ->assertJsonPath('vessel_id', $this->vessel->id);
});

it('finds the vessel by call sign when the file has no IMO number', function () {
    $match = openRequest($this->vessel, '035E');

    uploadWithoutRequest(matchFile('035E', 'SUNT7:103'))->assertCreated()->assertJsonPath('berthing_request_id', $match->id);
});

it('matches a voyage given in RFF+VON', function () {
    $match = openRequest($this->vessel, 'ALT7');

    uploadWithoutRequest(matchFile('UNKNOWN', references: ['alt7']))->assertCreated()->assertJsonPath('berthing_request_id', $match->id);
});

it('ignores closed requests', function (BerthingRequestStatus $status) {
    openRequest($this->vessel, '035E', $status);

    assertNothingStored(uploadWithoutRequest(matchFile('035E')), 'no_matching_request');
})->with([
    'completed' => [BerthingRequestStatus::Completed],
    'rejected' => [BerthingRequestStatus::Rejected],
    'cancelled' => [BerthingRequestStatus::Cancelled],
    'plan cancelled' => [BerthingRequestStatus::PlanCancelled],
]);

it('refuses with 422 when nothing matches', function (string $voyage, string $vesselId) {
    openRequest($this->vessel, '035E');

    assertNothingStored(uploadWithoutRequest(matchFile($voyage, $vesselId)), 'no_matching_request');
})->with([
    'unknown vessel' => ['035E', '9074729::11'],
    'other voyage' => ['036W', MATCH_IMO.'::11'],
    'no voyage' => ['UNKNOWN', MATCH_IMO.'::11'],
    'no vessel identification' => ['035E', ''],
]);

it('does not match another vessel with the same voyage', function () {
    openRequest(Vessel::factory()->create(), '035E');

    assertNothingStored(uploadWithoutRequest(matchFile('035E')), 'no_matching_request');
});

it('refuses with 422 when several open requests match', function () {
    $twin = Vessel::factory()->create(['call_sign' => 'SUNT7']);
    openRequest($this->vessel, '035E');
    openRequest($twin, '035E');

    assertNothingStored(uploadWithoutRequest(matchFile('035E', 'SUNT7:103')), 'several_matching_requests');
});

it('keeps the request staff choose, whatever the file says', function () {
    openRequest($this->vessel, '035E');
    $chosen = BerthingRequest::factory()->create();

    test()->actingAs($this->staff, 'web')->post('/api/v1/baplie-files', ['berthing_request_id' => $chosen->id, 'file' => matchFile('035E')])
        ->assertCreated()
        ->assertJsonPath('berthing_request_id', $chosen->id);
});

it('has a translation for both refusal keys', function (string $key) {
    expect(Lang::has($key))->toBeTrue();
})->with(['errors.baplie_files.no_matching_request', 'errors.baplie_files.several_matching_requests']);
