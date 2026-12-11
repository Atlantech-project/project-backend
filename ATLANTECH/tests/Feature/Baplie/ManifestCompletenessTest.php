<?php

use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Enums\ContainerManifestEntryFullEmpty;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\ContainerManifestEntry;
use App\Modules\Baplie\Services\ActiveManifestCompleteness;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\ManifestCompletenessCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;

/*
 * P3-H8: the manifest gate before customs approval (AIBD-035, CT-12). Only the ACTIVE file of the request counts; a line
 * is incomplete without `full_empty` or without `port_of_discharge`.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->request = BerthingRequest::factory()->create();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A manifest line of a file of the request; complete unless `$line` says otherwise.
 *
 * @param  array<string, mixed>  $line
 */
function manifestLine(BerthingRequest $request, BaplieFileStatus $fileStatus, array $line = []): ContainerManifestEntry
{
    $file = BaplieFile::factory()->create([
        'berthing_request_id' => $request->id, 'vessel_id' => $request->vessel_id, 'status' => $fileStatus,
    ]);

    return ContainerManifestEntry::factory()->create($line + [
        'baplie_file_id' => $file->id, 'full_empty' => ContainerManifestEntryFullEmpty::Full, 'port_of_discharge' => 'EGDAM',
    ]);
}

function assertManifestGate(BerthingRequest $request): void
{
    app(ManifestCompletenessCheck::class)->assertComplete($request->id);
}

test('the container resolves the gate to the BAPLIE implementation', function () {
    expect(app(ManifestCompletenessCheck::class))->toBeInstanceOf(ActiveManifestCompleteness::class);
});

test('a request with no ACTIVE file passes', function () {
    expect(fn () => assertManifestGate($this->request))->not->toThrow(ValidationException::class);
});

test('an ACTIVE file whose lines are all complete passes', function () {
    manifestLine($this->request, BaplieFileStatus::Active);

    expect(fn () => assertManifestGate($this->request))->not->toThrow(ValidationException::class);
});

test('a line without full_empty refuses with the manifest message', function () {
    manifestLine($this->request, BaplieFileStatus::Active, ['full_empty' => null]);

    try {
        assertManifestGate($this->request);
        $this->fail('The gate should have refused.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toBe(['manifest' => ['errors.berthing_requests.manifest_incomplete']]);
    }
});

test('a line without port_of_discharge refuses', function () {
    manifestLine($this->request, BaplieFileStatus::Active, ['port_of_discharge' => null]);

    expect(fn () => assertManifestGate($this->request))->toThrow(ValidationException::class);
});

test('one incomplete line among complete ones refuses', function () {
    $line = manifestLine($this->request, BaplieFileStatus::Active);
    ContainerManifestEntry::factory()->create([
        'baplie_file_id' => $line->baplie_file_id, 'full_empty' => ContainerManifestEntryFullEmpty::Empty, 'port_of_discharge' => null,
    ]);

    expect(fn () => assertManifestGate($this->request))->toThrow(ValidationException::class);
});

test('incomplete lines of files that are not ACTIVE do not count', function (BaplieFileStatus $status) {
    manifestLine($this->request, $status, ['full_empty' => null, 'port_of_discharge' => null]);

    expect(fn () => assertManifestGate($this->request))->not->toThrow(ValidationException::class);
})->with([
    'staged' => BaplieFileStatus::Staged,
    'replaced' => BaplieFileStatus::Replaced,
    'withdrawn' => BaplieFileStatus::Withdrawn,
]);

test('incomplete lines of another request do not count', function () {
    manifestLine(BerthingRequest::factory()->create(), BaplieFileStatus::Active, ['full_empty' => null]);

    expect(fn () => assertManifestGate($this->request))->not->toThrow(ValidationException::class);
});

test('the gate writes no audit row', function () {
    manifestLine($this->request, BaplieFileStatus::Active, ['full_empty' => null]);
    $before = AuditLog::query()->count();

    expect(fn () => assertManifestGate($this->request))->toThrow(ValidationException::class);
    expect(AuditLog::query()->count())->toBe($before);
});

test('the refusal key has a translation', function () {
    expect(Lang::has('errors.berthing_requests.manifest_incomplete'))->toBeTrue();
});
