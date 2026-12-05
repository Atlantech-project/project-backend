<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Support\BaplieHeader;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\PortProfile;
use App\Modules\MasterData\Models\Vessel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * P3-H2 auto-match (FR-BQ-02): without a chosen request, the file's IMO number and estimated arrival link it to exactly
 * one open request within 24 hours; anything else is 422 and nothing is stored. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/', 'Accept' => 'application/json']);
    $this->travelTo('2026-12-01T08:00:00Z');
    Storage::fake('baplie');
    AiJobPublisher::fake();
    PortProfile::factory()->create(['id' => 1, 'timezone' => 'Africa/Cairo']);
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->vessel = Vessel::factory()->create(['imo_number' => '9811000']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A header like the CT-24 starter files. Cairo is UTC+2 in December: 12:00 in the file is 10:00 UTC.
 */
function autoMatchContent(?string $eta = '202612101200', string $imo = '9811000::11'): string
{
    $arrival = $eta === null ? '' : "DTM+132:{$eta}:203'\n";

    return "UNA:+.? '\nUNB+UNOA:2+SENDER+RECEIVER+261201:0800+1'\nUNH+1+BAPLIE:D:95B:UN:SMDG22'\nBGM++1+9'\n"
        ."DTM+137:202612010800:203'\nTDT+20+001A+1++MSC:172:20+++{$imo}:MSC ALEXANDRIA'\n{$arrival}LOC+147+0010282'\n";
}

function autoMatchUpload(?string $content = null, array $fields = []): TestResponse
{
    return test()->actingAs(test()->staff, 'web')->post('/api/v1/baplie-files', [
        ...$fields,
        'file' => UploadedFile::fake()->createWithContent('bay-plan.edi', $content ?? autoMatchContent()),
    ]);
}

function autoMatchRequest(string $eta = '2026-12-10 10:00:00', array $attributes = []): BerthingRequest
{
    return BerthingRequest::factory()->create(['vessel_id' => test()->vessel->id, 'requested_eta' => $eta, ...$attributes]);
}

it('links the file to the one open request of the vessel inside the window', function (string $eta) {
    $match = autoMatchRequest($eta);
    BerthingRequest::factory()->create(['requested_eta' => '2026-12-10 10:00:00']);

    autoMatchUpload()->assertCreated()->assertJsonPath('berthing_request_id', $match->id)->assertJsonPath('vessel_id', $this->vessel->id);
})->with([
    'the same time' => ['2026-12-10 10:00:00'],
    'exactly 24 hours before' => ['2026-12-09 10:00:00'],
    'exactly 24 hours after' => ['2026-12-11 10:00:00'],
]);

it('asks for the request when none matches, and stores nothing', function (array $attributes, string $eta) {
    autoMatchRequest($eta, $attributes);

    autoMatchUpload()->assertUnprocessable()->assertJsonPath('errors.berthing_request_id.0', 'errors.baplie_files.match_none');

    expect(BaplieFile::query()->count())->toBe(0)
        ->and(Storage::disk('baplie')->allFiles())->toBe([]);
})->with([
    'a second outside the window' => [[], '2026-12-11 10:00:01'],
    'a cancelled request' => [['status' => BerthingRequestStatus::Cancelled], '2026-12-10 10:00:00'],
    'a rejected request' => [['status' => BerthingRequestStatus::Rejected], '2026-12-10 10:00:00'],
    'a completed request' => [['status' => BerthingRequestStatus::Completed], '2026-12-10 10:00:00'],
]);

it('asks for the request when several match', function () {
    autoMatchRequest('2026-12-10 02:00:00');
    autoMatchRequest('2026-12-10 20:00:00');

    autoMatchUpload()->assertUnprocessable()->assertJsonPath('errors.berthing_request_id.0', 'errors.baplie_files.match_several');

    expect(BaplieFile::query()->count())->toBe(0);
});

it('asks for the request when the file lacks what the match needs', function (string $content, string $reason) {
    autoMatchRequest();

    autoMatchUpload($content)->assertUnprocessable()->assertJsonPath('errors.berthing_request_id.0', 'errors.baplie_files.'.$reason);

    expect(BaplieFile::query()->count())->toBe(0);
})->with([
    'no arrival time' => [fn () => autoMatchContent(null), 'match_no_eta'],
    'an impossible date' => [fn () => autoMatchContent('202613401200'), 'match_no_eta'],
    'a call sign instead of the IMO' => [fn () => autoMatchContent(imo: 'DAAA:103:'), 'match_no_imo'],
    'a wrong check digit' => [fn () => autoMatchContent(imo: '9811001::11'), 'match_no_imo'],
    'not a BAPLIE file' => ['hello', 'match_no_imo'],
]);

it('keeps the chosen request, whatever the file says', function () {
    autoMatchRequest();
    $chosen = BerthingRequest::factory()->create();

    autoMatchUpload(fields: ['berthing_request_id' => $chosen->id])->assertCreated()->assertJsonPath('berthing_request_id', $chosen->id);
});

it('reads the header whatever the service characters, line breaks or released characters', function (string $content) {
    $path = tempnam(sys_get_temp_dir(), 'baplie');
    file_put_contents($path, $content);
    $header = BaplieHeader::read($path);
    unlink($path);

    expect($header->imoNumber)->toBe('9811000')->and($header->eta)->toBe('2026-12-10 12:00');
})->with([
    'no UNA, one line' => ["UNH+1'TDT+20+1+++X:172+++9811000:146:11:NAME'DTM+132:202612101200:203'"],
    'a two digit year' => ["TDT+20+1+++X+++9811000::11'DTM+132:2612101200:201'"],
    'a released quote in the name' => ["TDT+20+1+++X+++9811000::11:SHIP?'S'DTM+132:202612101200:203'"],
    'other service characters' => ['UNA|*.# ~TDT*20*1***X***9811000||11~DTM*132|202612101200|203~'],
]);
