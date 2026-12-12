<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Publishing\EnvelopeValidator;
use App\Modules\AiBridge\Services\AiRunDispatcher;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Enums\ContainerManifestEntryFullEmpty;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\ContainerManifestEntry;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestStatusHistory;
use App\Modules\Realtime\Sse\SseEventStore;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Recommendation\Services\Part1RunQueue;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;

/*
 * P3-I7: customs approval (FR-EW-01, FR-EW-02, SM-4). PRELIMINARY_APPROVED → CUSTOMS_APPROVED with a QUEUED Part 1 run in
 * the same transaction, C-01 after the commit (CT-09), 202; the manifest gate (P3-H8), the status edge, the version and
 * the role refuse it. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    Redis::connection()->del(config('realtime.stream_key'));
    $this->fake = AiJobPublisher::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function customsRequest(S $status = S::PreliminaryApproved): BerthingRequest
{
    return BerthingRequest::factory()->create(['status' => $status])->fresh();
}

function customsUrl(BerthingRequest $request): string
{
    return "/api/v1/berthing-requests/{$request->id}/customs-approval";
}

/**
 * A manifest line in a file of the request; complete unless `$line` says otherwise.
 *
 * @param  array<string, mixed>  $line
 */
function customsManifestLine(BerthingRequest $request, BaplieFileStatus $fileStatus, array $line = []): void
{
    $file = BaplieFile::factory()->create([
        'berthing_request_id' => $request->id, 'vessel_id' => $request->vessel_id, 'status' => $fileStatus,
    ]);

    ContainerManifestEntry::factory()->create($line + [
        'baplie_file_id' => $file->id, 'full_empty' => ContainerManifestEntryFullEmpty::Full, 'port_of_discharge' => 'EGDAM',
    ]);
}

function approveCustomsAs(mixed $test, BerthingRequest $request, ?string $version = null): TestResponse
{
    return $test->actingAs($test->staff, 'web')
        ->postJson(customsUrl($request), ['version' => $version ?? VersionToken::of($request)]);
}

/**
 * The request did not move and nothing was queued or sent.
 */
function expectNothingApproved(mixed $test, BerthingRequest $request, S $status): void
{
    expect($request->fresh()->status)->toBe($status)
        ->and(BerthingRequestStatusHistory::query()->where('berthing_request_id', $request->id)->count())->toBe(0)
        ->and(Part1Run::query()->count())->toBe(0)
        ->and(AiJobDispatch::query()->count())->toBe(0);
    $test->fake->assertNothingPublished();
}

it('approves, queues one Part 1 run and sends C-01 after the commit with a 202', function () {
    $request = customsRequest();

    $response = approveCustomsAs($this, $request)->assertStatus(202);

    $run = Part1Run::query()->sole();
    $history = BerthingRequestStatusHistory::query()->where('berthing_request_id', $request->id)->sole();
    $published = $this->fake->published(AiJobType::Part1Run);

    $response->assertJsonPath('id', $request->id)
        ->assertJsonPath('status', 'CUSTOMS_APPROVED')
        ->assertJsonPath('version', VersionToken::of($request->fresh()))
        ->assertJsonPath('status_history.0.to_status', 'CUSTOMS_APPROVED')
        ->assertJsonPath('part1_run.id', $run->id)
        ->assertJsonPath('part1_run.status', 'QUEUED')
        ->assertJsonStructure(['part1_run' => ['id', 'status', 'queued_at']]);

    // The body against `CustomsApprovalAccepted` (CT-02): every required key, the run status enum, the DateTime format.
    $schemas = Yaml::parseFile(base_path('openapi/port-api.yaml'))['components']['schemas'];
    [$requestPart, $runPart] = $schemas['CustomsApprovalAccepted']['allOf'];
    $runSchema = $runPart['properties']['part1_run'];

    expect($requestPart['$ref'])->toBe('#/components/schemas/BerthingRequest')
        ->and($response->json())->toHaveKeys([...$schemas['BerthingRequest']['required'], ...$runPart['required']])
        ->and($response->json('part1_run'))->toHaveKeys($runSchema['required'])
        ->and($runSchema['properties']['status']['enum'])->toContain($response->json('part1_run.status'))
        ->and($response->json('part1_run.queued_at'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/');

    expect($request->fresh()->status)->toBe(S::CustomsApproved)
        ->and($history->from_status)->toBe(S::PreliminaryApproved)
        ->and($history->changed_by)->toBe($this->staff->id)
        ->and($history->note)->toBeNull()
        ->and($run->berthing_request_id)->toBe($request->id)
        ->and($run->status)->toBe(RunStatus::Queued)
        ->and(AiJobDispatch::query()->sole()->send_count)->toBe(1)
        ->and(AuditLog::query()->where('entity_type', 'berthing_requests')->where('entity_id', $request->id)->sole())
        ->action->toBe(AuditLogAction::StatusChange)
        ->and(AuditLog::query()->where('entity_type', 'part1_runs')->where('entity_id', $run->id)->sole())
        ->action->toBe(AuditLogAction::Create)
        ->and($published)->toHaveCount(1)
        ->and($published[0])->toMatchArray([
            'job_type' => 'PART1_RUN',
            'run_id' => $run->id,
            'triggered_by_user_id' => null,
            'payload' => ['berthing_request_id' => $request->id, 'reason' => 'CUSTOMS_APPROVAL'],
        ]);
});

it('stores REQUEST_STATUS_CHANGED for the SSE stream after the commit', function () {
    $request = customsRequest();

    approveCustomsAs($this, $request)->assertStatus(202);

    $events = app(SseEventStore::class)->wait('0-0', 10);

    expect($events)->toHaveCount(1)
        ->and($events[0]->event)->toBe('REQUEST_STATUS_CHANGED')
        ->and(json_decode($events[0]->data, true))->toMatchArray(['id' => $request->id, 'status' => 'CUSTOMS_APPROVED']);
});

it('stores and sends nothing when the transaction fails after the run and dispatch were written', function () {
    $request = customsRequest();
    $audits = AuditLog::query()->count();
    $writtenBeforeFailure = null;

    // The real queue writes the run, its audit row and the dispatch, then the transaction fails.
    app()->instance(Part1RunQueue::class, new class(app(AiRunDispatcher::class), app(AuditService::class), $writtenBeforeFailure) extends Part1RunQueue
    {
        public function __construct(AiRunDispatcher $dispatcher, AuditService $audit, private mixed &$written)
        {
            parent::__construct($dispatcher, $audit);
        }

        public function queue(BerthingRequest $request, Part1RunReason $reason, ?User $actor, ?int $manualForecastRunId = null): Part1Run
        {
            parent::queue($request, $reason, $actor, $manualForecastRunId);
            $this->written = [Part1Run::query()->count(), AiJobDispatch::query()->count()];

            throw new RuntimeException('boom');
        }
    });

    approveCustomsAs($this, $request)->assertStatus(500);

    expect($writtenBeforeFailure)->toBe([1, 1])
        ->and(AuditLog::query()->count())->toBe($audits);
    expectNothingApproved($this, $request, S::PreliminaryApproved);
});

it('still answers 202 when Redis cannot be reached, and keeps the dispatch for the sweeper', function () {
    app()->instance(AiJobPublisher::class, new class(app(EnvelopeValidator::class)) extends AiJobPublisher
    {
        protected function push(string $queue, string $message): void
        {
            throw new RedisException('Connection refused');
        }
    });
    $request = customsRequest();

    approveCustomsAs($this, $request)->assertStatus(202)->assertJsonPath('part1_run.status', 'QUEUED');

    $dispatch = AiJobDispatch::query()->sole();

    expect($request->fresh()->status)->toBe(S::CustomsApproved)
        ->and($dispatch->send_count)->toBe(0)
        ->and($dispatch->last_error)->toBe('Connection refused');
});

it('refuses with 422 while a line of the ACTIVE manifest is incomplete, and audits no refusal', function (array $line) {
    $request = customsRequest();
    customsManifestLine($request, BaplieFileStatus::Active, $line);
    $audits = AuditLog::query()->count();

    approveCustomsAs($this, $request)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('errors.manifest.0', 'errors.berthing_requests.manifest_incomplete');

    expectNothingApproved($this, $request, S::PreliminaryApproved);
    expect(AuditLog::query()->count())->toBe($audits);
})->with([
    'no full or empty' => [['full_empty' => null]],
    'no port of discharge' => [['port_of_discharge' => null]],
]);

it('approves with no ACTIVE file, or when only a STAGED, REPLACED or WITHDRAWN file is incomplete', function (?BaplieFileStatus $fileStatus) {
    $request = customsRequest();

    if ($fileStatus !== null) {
        customsManifestLine($request, $fileStatus, ['full_empty' => null]);
    }

    customsManifestLine($request, BaplieFileStatus::Active);

    approveCustomsAs($this, $request)->assertStatus(202);
})->with([
    'complete ACTIVE file only' => [null],
    'incomplete STAGED file' => [BaplieFileStatus::Staged],
    'incomplete REPLACED file' => [BaplieFileStatus::Replaced],
    'incomplete WITHDRAWN file' => [BaplieFileStatus::Withdrawn],
]);

it('approves a request that has no BAPLIE file at all', function () {
    approveCustomsAs($this, customsRequest())->assertStatus(202);
});

it('answers 409 from every other status, even with an incomplete manifest, and audits the refusal', function () {
    foreach (S::cases() as $status) {
        if ($status === S::PreliminaryApproved) {
            continue;
        }

        $request = customsRequest($status);
        customsManifestLine($request, BaplieFileStatus::Active, ['full_empty' => null]);

        approveCustomsAs($this, $request)
            ->assertConflict()
            ->assertJsonPath('code', 'CONFLICT');

        expect($request->fresh()->status)->toBe($status)
            ->and(BerthingRequestStatusHistory::query()->where('berthing_request_id', $request->id)->count())->toBe(0)
            ->and(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)
                ->where('entity_type', 'berthing_requests')->where('entity_id', $request->id)->count())->toBe(1);
    }

    expect(Part1Run::query()->count())->toBe(0)
        ->and(AiJobDispatch::query()->count())->toBe(0);
    $this->fake->assertNothingPublished();
});

it('answers 409 VERSION_CONFLICT to a stale version, so a second click starts no second run', function () {
    $request = customsRequest();
    $version = VersionToken::of($request);

    approveCustomsAs($this, $request, $version)->assertStatus(202);
    approveCustomsAs($this, $request, $version)->assertConflict()->assertJsonPath('code', 'VERSION_CONFLICT');

    expect(Part1Run::query()->count())->toBe(1)
        ->and($this->fake->published(AiJobType::Part1Run))->toHaveCount(1);
});

it('answers 422 to a missing or malformed version', function (array $body) {
    $request = customsRequest();

    $this->actingAs($this->staff, 'web')->postJson(customsUrl($request), $body)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['errors' => ['version']]);

    expectNothingApproved($this, $request, S::PreliminaryApproved);
})->with([
    'missing' => [[]],
    'not a date-time' => [['version' => 'yesterday']],
]);

it('lets only Port Authority Staff approve', function (Role $role) {
    $request = customsRequest();

    $this->postJson(customsUrl($request), ['version' => VersionToken::of($request)])->assertUnauthorized();
    $this->actingAs(makeUserWithRole($role), 'web')
        ->postJson(customsUrl($request), ['version' => VersionToken::of($request)])
        ->assertForbidden();

    expectNothingApproved($this, $request, S::PreliminaryApproved);
})->with(array_values(array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::PortStaff)));

it('answers 404 for an unknown request', function () {
    $this->actingAs($this->staff, 'web')
        ->postJson('/api/v1/berthing-requests/999999/customs-approval', ['version' => VersionToken::format(now())])
        ->assertNotFound();
});
