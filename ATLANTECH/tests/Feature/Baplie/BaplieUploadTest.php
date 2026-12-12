<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Publishing\EnvelopeValidator;
use App\Modules\AiBridge\Testing\FakeAiJobPublisher;
use App\Modules\Baplie\Enums\BaplieFileParseStatus;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * P3-H1 `POST /baplie-files` (FR-BQ-01, FR-BQ-03, CT-12): the file on the `baplie` volume, the STAGED / PENDING row and its
 * QUEUED parse run in one transaction, the duplicate rule on `live_hash_key`, one parse at a time per request, and no
 * orphan file after a refusal. P3-H3: one C-04 job per accepted upload, sent after the commit. Rolled back after each test.
 */

const BAPLIE_CONTENT = "UNB+UNOA:2+SENDER+RECEIVER+261201:0800+1'\nUNH+1+BAPLIE:D:95B:UN:SMDG22'";
const UPLOAD_NOW = '2026-12-01T08:00:00Z';

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/', 'Accept' => 'application/json']);
    $this->travelTo(UPLOAD_NOW);
    Storage::fake('baplie');
    $this->publisher = AiJobPublisher::fake();

    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->berthingRequest = BerthingRequest::factory()->create();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function baplieUpload(?int $berthingRequestId = null, ?UploadedFile $file = null): TestResponse
{
    return test()->actingAs(test()->staff, 'web')->post('/api/v1/baplie-files', [
        'berthing_request_id' => $berthingRequestId ?? test()->berthingRequest->id,
        'file' => $file ?? UploadedFile::fake()->createWithContent('bay-plan.EDI', BAPLIE_CONTENT),
    ]);
}

/**
 * An earlier copy of the test file for a request.
 *
 * @param  array<string, mixed>  $attributes
 */
function earlierCopy(BerthingRequest $berthingRequest, array $attributes = []): BaplieFile
{
    return BaplieFile::factory()->create([
        'vessel_id' => $berthingRequest->vessel_id,
        'berthing_request_id' => $berthingRequest->id,
        'file_hash_sha256' => hash('sha256', BAPLIE_CONTENT),
        'storage_path' => $berthingRequest->id.'/'.hash('sha256', BAPLIE_CONTENT).'.edi',
        'parse_status' => BaplieFileParseStatus::Parsed,
        'status' => BaplieFileStatus::Active,
        ...$attributes,
    ]);
}

it('uploads a file as STAGED and PENDING and keeps the storage path private', function () {
    $hash = hash('sha256', BAPLIE_CONTENT);

    $response = baplieUpload()
        ->assertCreated()
        ->assertJsonPath('berthing_request_id', $this->berthingRequest->id)
        ->assertJsonPath('vessel_id', $this->berthingRequest->vessel_id)
        ->assertJsonPath('file_hash_sha256', $hash)
        ->assertJsonPath('status', 'STAGED')
        ->assertJsonPath('parse_status', 'PENDING')
        ->assertJsonPath('is_manually_corrected', false)
        ->assertJsonPath('uploaded_by', $this->staff->id)
        ->assertJsonMissingPath('storage_path')
        ->assertJsonMissingPath('staged_payload');

    $baplieFile = BaplieFile::query()->sole();

    expect($response->json('version'))->toBeString()->not->toBeEmpty()
        ->and($baplieFile->storage_path)->toBe($this->berthingRequest->id.'/'.$hash.'.edi')
        ->and($baplieFile->uploaded_at->toIso8601ZuluString())->toBe('2026-12-01T08:00:00Z');
    Storage::disk('baplie')->assertExists($baplieFile->storage_path);
    expect(Storage::disk('baplie')->get($baplieFile->storage_path))->toBe(BAPLIE_CONTENT);
});

it('creates a QUEUED parse run with source FILE and audits both rows', function () {
    baplieUpload()->assertCreated();

    $baplieFile = BaplieFile::query()->sole();
    $parseRun = BaplieParseRun::query()->sole();

    expect($parseRun->baplie_file_id)->toBe($baplieFile->id)
        ->and($parseRun->status->value)->toBe('QUEUED')
        ->and($parseRun->source->value)->toBe('FILE')
        ->and($parseRun->triggered_by)->toBe($this->staff->id)
        ->and(AuditLog::query()->where('action', AuditLogAction::Create)->pluck('entity_type')->all())
        ->toBe(['baplie_files', 'baplie_parse_runs']);
});

it('sends one BAPLIE_PARSE job for the new parse run', function () {
    baplieUpload()->assertCreated();

    $baplieFile = BaplieFile::query()->sole();
    $parseRun = BaplieParseRun::query()->sole();
    $messages = $this->publisher->published(AiJobType::BaplieParse);

    expect($messages)->toHaveCount(1)
        ->and($messages[0]['run_id'])->toBe($parseRun->id)
        ->and($messages[0]['triggered_by_user_id'])->toBe($this->staff->id)
        ->and($messages[0]['payload'])->toEqual(['baplie_file_id' => $baplieFile->id, 'source' => 'FILE'])
        ->and(AiJobDispatch::query()->sole()->send_count)->toBe(1);
});

it('sends the job only after the upload has committed', function () {
    $publisher = new class(app(EnvelopeValidator::class)) extends FakeAiJobPublisher
    {
        public ?int $transactionLevelAtPush = null;

        protected function push(string $queue, string $message): void
        {
            $this->transactionLevelAtPush = DB::transactionLevel();
        }
    };
    app()->instance(AiJobPublisher::class, $publisher);

    baplieUpload()->assertCreated();

    // Level 1 is the test's own transaction: the upload's transaction is already closed.
    expect($publisher->transactionLevelAtPush)->toBe(1);
});

it('still answers 201 and keeps the job for the sweeper when it cannot be sent', function () {
    app()->instance(AiJobPublisher::class, new class(app(EnvelopeValidator::class)) extends FakeAiJobPublisher
    {
        protected function push(string $queue, string $message): void
        {
            throw new RuntimeException('Redis is down');
        }
    });

    baplieUpload()->assertCreated();

    expect(BaplieParseRun::query()->sole()->status->value)->toBe('QUEUED');
    Storage::disk('baplie')->assertExists(BaplieFile::query()->sole()->storage_path);
    $dispatch = AiJobDispatch::query()->sole();
    expect($dispatch->send_count)->toBe(0)
        ->and($dispatch->last_error)->toBe('Redis is down');
});

it('refuses the same file for the same request with 409, audited, and keeps the earlier file', function () {
    $earlier = earlierCopy($this->berthingRequest);
    Storage::disk('baplie')->put($earlier->storage_path, BAPLIE_CONTENT);

    baplieUpload()
        ->assertStatus(409)
        ->assertJsonPath('code', 'CONFLICT')
        ->assertJsonPath('detail', __('errors.baplie_files.duplicate_file'))
        ->assertJsonPath('message_key', 'errors.baplie_files.duplicate_file');

    $rejected = AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->sole();

    expect(BaplieFile::query()->count())->toBe(1)
        ->and(BaplieParseRun::query()->count())->toBe(0)
        ->and($rejected->entity_type)->toBe('berthing_requests')
        ->and($rejected->entity_id)->toBe($this->berthingRequest->id)
        ->and($rejected->after_state['reason'])->toBe('duplicate_file');
    Storage::disk('baplie')->assertExists($earlier->storage_path);
    $this->publisher->assertNothingPublished();
});

it('reports a duplicate of the pending file as a duplicate', function () {
    earlierCopy($this->berthingRequest, ['parse_status' => BaplieFileParseStatus::Pending, 'status' => BaplieFileStatus::Staged]);

    baplieUpload()->assertStatus(409)->assertJsonPath('detail', __('errors.baplie_files.duplicate_file'));
});

it('accepts the same file again once the earlier copy is WITHDRAWN', function () {
    earlierCopy($this->berthingRequest, ['status' => BaplieFileStatus::Withdrawn]);

    baplieUpload()->assertCreated();

    expect(BaplieFile::query()->where('status', BaplieFileStatus::Staged)->count())->toBe(1);
});

it('accepts the same file for another request', function () {
    earlierCopy($this->berthingRequest);
    $other = BerthingRequest::factory()->create();

    baplieUpload($other->id)->assertCreated()->assertJsonPath('berthing_request_id', $other->id);
});

it('refuses a new file while another file of the request waits for its parse with 409', function () {
    BaplieFile::factory()->create([
        'vessel_id' => $this->berthingRequest->vessel_id,
        'berthing_request_id' => $this->berthingRequest->id,
    ]);

    baplieUpload()
        ->assertStatus(409)
        ->assertJsonPath('code', 'CONFLICT')
        ->assertJsonPath('detail', __('errors.baplie_files.parse_pending'))
        ->assertJsonPath('message_key', 'errors.baplie_files.parse_pending');

    expect(BaplieFile::query()->count())->toBe(1)
        ->and(Storage::disk('baplie')->allFiles())->toBe([]);
    $this->publisher->assertNothingPublished();
});

it('does not count a withdrawn pending file as waiting for its parse', function () {
    BaplieFile::factory()->create([
        'vessel_id' => $this->berthingRequest->vessel_id,
        'berthing_request_id' => $this->berthingRequest->id,
        'status' => BaplieFileStatus::Withdrawn,
    ]);

    baplieUpload()->assertCreated();
});

it('maps a unique-index race on the live hash to the same 409', function () {
    BaplieFile::creating(function (BaplieFile $baplieFile): void {
        DB::table('baplie_files')->insert([
            'vessel_id' => $baplieFile->vessel_id,
            'berthing_request_id' => $baplieFile->berthing_request_id,
            'uploaded_by' => $baplieFile->uploaded_by,
            'file_hash_sha256' => $baplieFile->file_hash_sha256,
            'storage_path' => 'other/path.edi',
            'parse_status' => 'PARSED',
            'status' => 'ACTIVE',
        ]);
    });

    baplieUpload()
        ->assertStatus(409)
        ->assertJsonPath('detail', __('errors.baplie_files.duplicate_file'))
        ->assertJsonPath('message_key', 'errors.baplie_files.duplicate_file');

    expect(Storage::disk('baplie')->allFiles())->toBe([]);
    $this->publisher->assertNothingPublished();
});

it('deletes the stored file when the transaction fails', function () {
    BaplieParseRun::creating(fn () => throw new RuntimeException('database down'));

    $this->withoutExceptionHandling();

    expect(fn () => baplieUpload())->toThrow(RuntimeException::class, 'database down')
        ->and(BaplieFile::query()->count())->toBe(0)
        ->and(Storage::disk('baplie')->allFiles())->toBe([]);
    $this->publisher->assertNothingPublished();
});

it('keeps a file that an earlier withdrawn copy still uses when the upload is refused as parse pending', function () {
    $withdrawn = earlierCopy($this->berthingRequest, ['status' => BaplieFileStatus::Withdrawn]);
    Storage::disk('baplie')->put($withdrawn->storage_path, BAPLIE_CONTENT);
    BaplieFile::factory()->create([
        'vessel_id' => $this->berthingRequest->vessel_id,
        'berthing_request_id' => $this->berthingRequest->id,
    ]);

    baplieUpload()->assertStatus(409)->assertJsonPath('detail', __('errors.baplie_files.parse_pending'));

    Storage::disk('baplie')->assertExists($withdrawn->storage_path);
});

it('keeps a file that an earlier withdrawn copy still uses when the transaction fails', function () {
    $withdrawn = earlierCopy($this->berthingRequest, ['status' => BaplieFileStatus::Withdrawn]);
    Storage::disk('baplie')->put($withdrawn->storage_path, BAPLIE_CONTENT);
    BaplieParseRun::creating(fn () => throw new RuntimeException('database down'));

    $this->withoutExceptionHandling();

    expect(fn () => baplieUpload())->toThrow(RuntimeException::class, 'database down');
    Storage::disk('baplie')->assertExists($withdrawn->storage_path);
});

it('writes the file again when a failed parallel upload removed it before the lock', function () {
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'for update') && str_contains($query->sql, 'berthing_requests')) {
            Storage::disk('baplie')->deleteDirectory((string) test()->berthingRequest->id);
        }
    });

    baplieUpload()->assertCreated();

    $storagePath = BaplieFile::query()->sole()->storage_path;
    Storage::disk('baplie')->assertExists($storagePath);
    expect(Storage::disk('baplie')->get($storagePath))->toBe(BAPLIE_CONTENT);
});

it('still answers 409 and audits it when the file cleanup fails', function () {
    Exceptions::fake();
    BaplieFile::factory()->create([
        'vessel_id' => $this->berthingRequest->vessel_id,
        'berthing_request_id' => $this->berthingRequest->id,
    ]);
    $requestLocks = 0;
    DB::listen(function (QueryExecuted $query) use (&$requestLocks): void {
        if (str_contains($query->sql, 'for update') && str_contains($query->sql, 'berthing_requests') && ++$requestLocks === 2) {
            throw new RuntimeException('lock wait timeout');
        }
    });

    baplieUpload()
        ->assertStatus(409)
        ->assertJsonPath('detail', __('errors.baplie_files.parse_pending'))
        ->assertJsonPath('message_key', 'errors.baplie_files.parse_pending');

    expect(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->sole()->after_state['reason'])->toBe('parse_pending');
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'lock wait timeout');
});

it('refuses a closed request with 422 and stores nothing', function (BerthingRequestStatus $status) {
    $closedRequest = BerthingRequest::factory()->create(['status' => $status]);

    $response = baplieUpload($closedRequest->id)->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');

    expect($response->json('errors.berthing_request_id'))->toBe(['errors.baplie_files.request_closed'])
        ->and(BaplieFile::query()->count())->toBe(0)
        ->and(Storage::disk('baplie')->allFiles())->toBe([]);
    $this->publisher->assertNothingPublished();
})->with([
    'completed' => [BerthingRequestStatus::Completed],
    'rejected' => [BerthingRequestStatus::Rejected],
    'cancelled' => [BerthingRequestStatus::Cancelled],
    'plan cancelled' => [BerthingRequestStatus::PlanCancelled],
]);

it('refuses a missing or unknown request with 422', function (?int $berthingRequestId) {
    test()->actingAs($this->staff, 'web')->post('/api/v1/baplie-files', array_filter([
        'berthing_request_id' => $berthingRequestId,
        'file' => UploadedFile::fake()->createWithContent('bay.edi', BAPLIE_CONTENT),
    ]))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['berthing_request_id']]);

    expect(BaplieFile::query()->count())->toBe(0);
})->with([
    'missing' => [null],
    'unknown' => [999_999_999],
]);

it('refuses a missing, oversized or wrongly named file with 422', function (?UploadedFile $file) {
    test()->actingAs($this->staff, 'web')->post('/api/v1/baplie-files', array_filter([
        'berthing_request_id' => $this->berthingRequest->id,
        'file' => $file,
    ]))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['file']]);

    expect(BaplieFile::query()->count())->toBe(0)
        ->and(Storage::disk('baplie')->allFiles())->toBe([]);
})->with([
    'missing' => fn () => null,
    'over 10 MB' => fn () => UploadedFile::fake()->create('bay.edi', 10241),
    'pdf' => fn () => UploadedFile::fake()->createWithContent('bay.pdf', BAPLIE_CONTENT),
]);

it('accepts the .txt and .baplie extensions', function (string $name) {
    baplieUpload(file: UploadedFile::fake()->createWithContent($name, BAPLIE_CONTENT))->assertCreated();
})->with(['bay.txt', 'bay.baplie']);

it('refuses a user without baplie.manage with 403 and a guest with 401', function () {
    $this->actingAs(makeUserWithRole(Role::TerminalOfficer), 'web')
        ->post('/api/v1/baplie-files', ['berthing_request_id' => $this->berthingRequest->id])
        ->assertForbidden();

    auth()->forgetGuards();

    $this->post('/api/v1/baplie-files', ['berthing_request_id' => $this->berthingRequest->id])
        ->assertUnauthorized();
});
