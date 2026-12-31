<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Baplie\Enums\BaplieFileParseStatus;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * P3-H5 withdraw (FR-BQ-12, sequence 2.8): WITHDRAWN without deleting anything, the latest REPLACED file ACTIVE again,
 * 409 while a confirmed plan may have used the file, 422 twice, the version and the roles. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/', 'Accept' => 'application/json']);
    Storage::fake('baplie');
    AiJobPublisher::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->berthingRequest = BerthingRequest::factory()->create();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function revision(BaplieFileStatus $status, string $uploadedAt = '2026-12-01 08:00:00', ?BerthingRequest $berthingRequest = null): BaplieFile
{
    $berthingRequest ??= test()->berthingRequest;
    $hash = hash('sha256', $status->value.$uploadedAt.$berthingRequest->id);

    return BaplieFile::factory()->create([
        'vessel_id' => $berthingRequest->vessel_id,
        'berthing_request_id' => $berthingRequest->id,
        'file_hash_sha256' => $hash,
        'storage_path' => $berthingRequest->id.'/'.$hash.'.edi',
        'status' => $status,
        'parse_status' => BaplieFileParseStatus::Parsed,
        'uploaded_at' => $uploadedAt,
    ])->fresh();
}

function withdraw(BaplieFile $file, ?string $version = null): TestResponse
{
    return test()->actingAs(test()->staff, 'web')
        ->postJson("/api/v1/baplie-files/{$file->id}/withdraw", ['version' => $version ?? VersionToken::of($file)]);
}

it('withdraws a file, keeps its row and its bytes, and audits it', function () {
    $file = revision(BaplieFileStatus::Staged);
    Storage::disk('baplie')->put($file->storage_path, 'bytes');

    withdraw($file)->assertOk()->assertJsonPath('status', 'WITHDRAWN');

    $row = AuditLog::query()->where('entity_type', 'baplie_files')->sole();

    expect($file->fresh()->status)->toBe(BaplieFileStatus::Withdrawn)
        ->and(Storage::disk('baplie')->exists($file->storage_path))->toBeTrue()
        ->and($row->action)->toBe(AuditLogAction::Update)
        ->and($row->actor_id)->toBe($this->staff->id)
        ->and($row->before_state['status'])->toBe('STAGED')
        ->and($row->after_state['status'])->toBe('WITHDRAWN');
});

it('makes the latest replaced file of the request active again when the active one is withdrawn', function () {
    $oldest = revision(BaplieFileStatus::Replaced, '2026-12-01 08:00:00');
    $latest = revision(BaplieFileStatus::Replaced, '2026-12-02 08:00:00');
    $active = revision(BaplieFileStatus::Active, '2026-12-03 08:00:00');
    $other = revision(BaplieFileStatus::Replaced, '2026-12-04 08:00:00', BerthingRequest::factory()->create());

    withdraw($active)->assertOk();

    expect($active->fresh()->status)->toBe(BaplieFileStatus::Withdrawn)
        ->and($latest->fresh()->status)->toBe(BaplieFileStatus::Active)
        ->and($oldest->fresh()->status)->toBe(BaplieFileStatus::Replaced)
        ->and($other->fresh()->status)->toBe(BaplieFileStatus::Replaced)
        ->and(AuditLog::query()->where('entity_type', 'baplie_files')->count())->toBe(2);
});

it('leaves no active file when there is nothing to go back to', function () {
    $active = revision(BaplieFileStatus::Active);
    $staged = revision(BaplieFileStatus::Staged, '2026-12-02 08:00:00');

    withdraw($active)->assertOk();

    expect(BaplieFile::query()->where('status', BaplieFileStatus::Active)->count())->toBe(0)
        ->and($staged->fresh()->status)->toBe(BaplieFileStatus::Staged);
});

it('does not touch the active file when a replaced or staged one is withdrawn', function (BaplieFileStatus $status) {
    $active = revision(BaplieFileStatus::Active, '2026-12-03 08:00:00');
    $file = revision($status);

    withdraw($file)->assertOk();

    expect($active->fresh()->status)->toBe(BaplieFileStatus::Active);
})->with([BaplieFileStatus::Replaced, BaplieFileStatus::Staged]);

it('refuses a file a confirmed plan may have used, and changes nothing', function (BaplieFileStatus $status) {
    DB::table('berthing_requests')->where('id', $this->berthingRequest->id)->update(['status' => 'PLAN_CONFIRMED']);
    $file = revision($status);

    withdraw($file)->assertConflict()->assertJsonPath('code', 'CONFLICT')->assertJsonPath('message_key', 'errors.baplie_files.used_by_plan');

    expect($file->fresh()->status)->toBe($status)
        ->and(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->count())->toBe(1);
})->with([BaplieFileStatus::Active, BaplieFileStatus::Replaced]);

it('withdraws a file that was never in use while the plan is confirmed, and any file once the plan is cancelled', function () {
    DB::table('berthing_requests')->where('id', $this->berthingRequest->id)->update(['status' => 'PLAN_CONFIRMED']);
    withdraw(revision(BaplieFileStatus::Staged))->assertOk();

    DB::table('berthing_requests')->where('id', $this->berthingRequest->id)->update(['status' => 'PLAN_CANCELLED']);
    withdraw(revision(BaplieFileStatus::Active))->assertOk();
});

it('answers 422 for a file already withdrawn', function () {
    $file = revision(BaplieFileStatus::Withdrawn);

    withdraw($file)->assertUnprocessable()->assertJsonPath('errors.status.0', 'errors.baplie_files.already_withdrawn');

    expect(AuditLog::query()->count())->toBe(0);
});

it('allows the same bytes to be uploaded again after a withdrawal, sharing the path', function () {
    $upload = fn () => $this->actingAs($this->staff, 'web')->post('/api/v1/baplie-files', [
        'berthing_request_id' => $this->berthingRequest->id,
        'file' => UploadedFile::fake()->createWithContent('plan.edi', 'UNB+x'),
    ]);

    $first = BaplieFile::query()->findOrFail($upload()->assertCreated()->json('id'));
    withdraw($first)->assertOk();
    $second = BaplieFile::query()->findOrFail($upload()->assertCreated()->json('id'));

    expect($second->storage_path)->toBe($first->storage_path)
        ->and(Storage::disk('baplie')->exists($second->storage_path))->toBeTrue();
});

it('refuses a stale version, other roles and an unknown file', function () {
    $file = revision(BaplieFileStatus::Active);
    $url = "/api/v1/baplie-files/{$file->id}/withdraw";

    $this->postJson($url, ['version' => VersionToken::of($file)])->assertUnauthorized();
    $this->actingAs(makeUserWithRole(Role::PortGm), 'web')->postJson($url, ['version' => VersionToken::of($file)])->assertForbidden();
    withdraw($file, '2000-01-01T00:00:00.000000Z')->assertConflict()->assertJsonPath('code', 'VERSION_CONFLICT');
    $this->actingAs($this->staff, 'web')->postJson('/api/v1/baplie-files/999999/withdraw', ['version' => VersionToken::of($file)])->assertNotFound();

    expect($file->fresh()->status)->toBe(BaplieFileStatus::Active);
});
