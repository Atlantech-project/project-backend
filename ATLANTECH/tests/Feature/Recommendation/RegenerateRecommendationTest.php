<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Enums\SolverRunTriggerType;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\RecommendationRegeneration;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * P4-K3: POST /api/v1/berthing-requests/{id}/recommendation/regenerate (FR-RC-15, CT-10 `MANUAL`). Rolled back after each
 * test.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->publisher = AiJobPublisher::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function regenerableRequest(S $status = S::RecommendationGenerated): BerthingRequest
{
    return BerthingRequest::factory()->create(['status' => $status])->fresh();
}

/**
 * A run whose dispatched job names the requests.
 */
function regenerateRunOf(array $requestIds, SolverRunStatus $status): SolverRun
{
    $run = SolverRun::factory()->create(['status' => $status, 'finished_at' => $status === SolverRunStatus::Optimal ? now() : null]);
    AiJobDispatch::factory()->create([
        'job_type' => RunJobType::Part2Solve,
        'run_id' => $run->id,
        'payload' => ['trigger_type' => 'NEW_REQUEST', 'triggers' => [['trigger_type' => 'NEW_REQUEST', 'berthing_request_ids' => $requestIds]]],
    ]);

    return $run;
}

function regenerableVersion(BerthingRequest $request, RecommendationStatus $status = RecommendationStatus::PendingReview): Recommendation
{
    return Recommendation::factory()->create([
        'solver_run_id' => regenerateRunOf([$request->id], SolverRunStatus::Optimal)->id,
        'berthing_request_id' => $request->id,
        'terminal_id' => $request->requested_terminal_id,
        'entry_window_proposal_id' => EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id])->id,
        'status' => $status,
    ])->fresh();
}

/**
 * @param  array<string, mixed>  $body
 */
function regenerate(mixed $test, BerthingRequest $request, array $body): TestResponse
{
    return $test->actingAs($test->staff, 'web')->postJson("/api/v1/berthing-requests/{$request->id}/recommendation/regenerate", $body);
}

function regenerationRefusals(BerthingRequest $request): array
{
    return AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)
        ->where('entity_type', 'berthing_requests')->where('entity_id', $request->id)
        ->get()->map(fn (AuditLog $row): string => $row->after_state['reason'])->all();
}

function expectNothingRequested(mixed $test, BerthingRequest $request): void
{
    expect(Part2HeldTrigger::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', AuditLogAction::Update)->where('entity_type', 'berthing_requests')->where('entity_id', $request->id)->count())->toBe(0);
    $test->publisher->assertNothingPublished();
}

it('sends one MANUAL solve of the user after the commit and keeps the current version', function () {
    $request = regenerableRequest();
    $current = regenerableVersion($request);

    regenerate($this, $request, ['version' => VersionToken::of($current), 'context_note' => 'Berth 3 is free again'])
        ->assertStatus(202)
        ->assertExactJson(['accepted' => true]);

    $run = SolverRun::query()->latest('id')->first();
    $sent = $this->publisher->published(AiJobType::Part2Solve);
    $audit = AuditLog::query()->where('entity_type', 'berthing_requests')->where('entity_id', $request->id)->sole();

    expect($run->trigger_type)->toBe(SolverRunTriggerType::Manual)
        ->and($run->triggered_by)->toBe($this->staff->id)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]['payload']['trigger_type'])->toBe('MANUAL')
        ->and($sent[0]['payload']['triggers'])->toHaveCount(1)
        ->and($sent[0]['payload']['triggers'][0])->toMatchArray([
            'trigger_type' => 'MANUAL',
            'berthing_request_ids' => [$request->id],
            'requested_by_user_id' => $this->staff->id,
            'context_note' => 'Berth 3 is free again',
        ])
        ->and(Part2HeldTrigger::query()->count())->toBe(0)
        ->and($audit->action)->toBe(AuditLogAction::Update)
        ->and($audit->actor_id)->toBe($this->staff->id)
        ->and($audit->after_state)->toEqual(['regeneration_requested' => true, 'recommendation_id' => $current->id])
        ->and($request->fresh()->status)->toBe(S::RecommendationGenerated)
        ->and($current->fresh()->status)->toBe(RecommendationStatus::PendingReview);
});

it('regenerates a request whose solve found no plan, with a null version and no note', function () {
    $request = regenerableRequest(S::EntryWindowConfirmed);

    regenerate($this, $request, ['version' => null])->assertStatus(202);

    expect($this->publisher->published(AiJobType::Part2Solve))->toHaveCount(1)
        ->and(AuditLog::query()->where('entity_type', 'berthing_requests')->where('entity_id', $request->id)->sole()->after_state)
        ->toEqual(['regeneration_requested' => true, 'recommendation_id' => null]);
});

it('holds the trigger while a solve for another request is active', function (SolverRunStatus $active) {
    $request = regenerableRequest();
    $current = regenerableVersion($request);
    regenerateRunOf([regenerableRequest()->id], $active);

    regenerate($this, $request, ['version' => VersionToken::of($current)])->assertStatus(202);

    $held = Part2HeldTrigger::query()->sole();

    expect($held->trigger_type)->toBe(SolverRunTriggerType::Manual)
        ->and($held->berthing_request_ids)->toBe([$request->id]);
    $this->publisher->assertNothingPublished();
})->with([SolverRunStatus::Queued, SolverRunStatus::Running]);

it('locks the request before it reads anything, and locks nothing else before the trigger is stored', function () {
    $request = regenerableRequest();
    $current = regenerableVersion($request);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    app(RecommendationRegeneration::class)->request($request, VersionToken::of($current), null, $this->staff, 'POST /regenerate');

    $stored = array_find_key($statements, fn (string $sql): bool => str_starts_with($sql, 'insert into `part2_held_triggers`'));
    $locks = array_filter(array_slice($statements, 0, $stored), fn (string $sql): bool => str_contains($sql, 'for update') || str_contains($sql, 'for share'));

    expect(array_keys($locks))->toBe([0])
        ->and($statements[0])->toContain('from `berthing_requests`')->toEndWith('for update');
});

it('stores and sends nothing when the audit row fails', function () {
    $request = regenerableRequest();
    $current = regenerableVersion($request);
    $heldBeforeFailure = null;

    app()->instance(AuditService::class, new class($heldBeforeFailure) extends AuditService
    {
        public function __construct(private mixed &$held) {}

        public function record(AuditLogAction $action, string $entityType, ?int $entityId, ?int $actorId, ?array $before, ?array $after): AuditLog
        {
            $this->held = Part2HeldTrigger::query()->count();

            throw new RuntimeException('boom');
        }
    });

    regenerate($this, $request, ['version' => VersionToken::of($current)])->assertStatus(500);

    expect($heldBeforeFailure)->toBe(1);
    expectNothingRequested($this, $request);
});

it('refuses a confirmed plan with its own message', function () {
    $request = regenerableRequest(S::PlanConfirmed);
    $confirmed = regenerableVersion($request, RecommendationStatus::Confirmed);

    regenerate($this, $request, ['version' => VersionToken::of($confirmed)])
        ->assertConflict()
        ->assertJsonPath('code', 'CONFLICT')
        ->assertJsonPath('message_key', 'errors.recommendations.plan_confirmed')
        ->assertJsonPath('detail', __('errors.recommendations.plan_confirmed'));

    expectNothingRequested($this, $request);
    expect(regenerationRefusals($request))->toBe(['plan_confirmed']);
});

it('answers a stale version before a confirmed plan (FR-GL-01)', function () {
    $request = regenerableRequest(S::PlanConfirmed);
    $confirmed = regenerableVersion($request, RecommendationStatus::Confirmed);

    regenerate($this, $request, ['version' => VersionToken::format(now()->subDay())])
        ->assertConflict()
        ->assertJsonPath('code', 'VERSION_CONFLICT')
        ->assertJsonPath('current.id', $confirmed->id);

    expectNothingRequested($this, $request);
    expect(regenerationRefusals($request))->toBe(['stale_version']);
});

it('refuses every other status', function () {
    foreach (S::cases() as $status) {
        if (in_array($status, [S::EntryWindowConfirmed, S::RecommendationGenerated, S::PlanConfirmed], true)) {
            continue;
        }

        $request = regenerableRequest($status);

        regenerate($this, $request, ['version' => null])
            ->assertConflict()
            ->assertJsonPath('message_key', 'errors.berthing_requests.illegal_transition');

        expectNothingRequested($this, $request);
        expect(regenerationRefusals($request))->toBe(['illegal_transition']);
    }
});

it('refuses a version that is not the current one, and says which is', function (Closure $sent) {
    $request = regenerableRequest();
    $old = regenerableVersion($request, RecommendationStatus::Replaced);
    // The two rows can be written within the same microsecond.
    DB::table('recommendations')->where('id', $old->id)->update(['updated_at' => '2026-12-01 08:00:00.000001']);
    $current = regenerableVersion($request);

    regenerate($this, $request, ['version' => $sent($old->fresh(), $request)])
        ->assertConflict()
        ->assertJsonPath('code', 'VERSION_CONFLICT')
        ->assertJsonPath('current', ['id' => $current->id, 'version' => VersionToken::of($current)]);

    expectNothingRequested($this, $request);
    expect(regenerationRefusals($request))->toBe(['stale_version']);
})->with([
    'the replaced version' => [fn (Recommendation $old, BerthingRequest $request): string => VersionToken::of($old)],
    'the version of the request' => [fn (Recommendation $old, BerthingRequest $request): string => VersionToken::of($request)],
    'null' => [fn (Recommendation $old, BerthingRequest $request): ?string => null],
]);

it('refuses a version when the request has no recommendation', function () {
    $request = regenerableRequest(S::EntryWindowConfirmed);

    regenerate($this, $request, ['version' => VersionToken::of($request)])
        ->assertConflict()
        ->assertJsonPath('code', 'VERSION_CONFLICT')
        ->assertJsonPath('current', ['id' => null, 'version' => null]);

    expectNothingRequested($this, $request);
});

it('refuses while a solve for this request is active', function (SolverRunStatus $active) {
    $request = regenerableRequest();
    $current = regenerableVersion($request);
    regenerateRunOf([regenerableRequest()->id, $request->id], $active);

    regenerate($this, $request, ['version' => VersionToken::of($current)])
        ->assertConflict()
        ->assertJsonPath('message_key', 'errors.recommendations.regeneration_pending');

    expectNothingRequested($this, $request);
    expect(regenerationRefusals($request))->toBe(['regeneration_pending']);
})->with([SolverRunStatus::Queued, SolverRunStatus::Running]);

it('refuses a second click, whether the first one is held or already sent', function (bool $held) {
    $request = regenerableRequest();
    $version = VersionToken::of(regenerableVersion($request));

    if ($held) {
        regenerateRunOf([regenerableRequest()->id], SolverRunStatus::Running);
    }

    regenerate($this, $request, ['version' => $version])->assertStatus(202);
    regenerate($this, $request, ['version' => $version])
        ->assertConflict()
        ->assertJsonPath('message_key', 'errors.recommendations.regeneration_pending');

    expect(Part2HeldTrigger::query()->count())->toBe($held ? 1 : 0)
        ->and($this->publisher->published(AiJobType::Part2Solve))->toHaveCount($held ? 0 : 1);
})->with(['held' => true, 'sent' => false]);

it('answers 422 to a bad body and stores nothing', function (array $body, string $field) {
    $request = regenerableRequest(S::EntryWindowConfirmed);

    regenerate($this, $request, $body)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['errors' => [$field]]);

    expectNothingRequested($this, $request);
})->with([
    'no version' => [[], 'version'],
    'version is not a token' => [['version' => 'yesterday'], 'version'],
    'note over 500 characters' => [['version' => null, 'context_note' => str_repeat('م', 501)], 'context_note'],
    'note is not text' => [['version' => null, 'context_note' => ['a']], 'context_note'],
]);

it('accepts a note of 500 Arabic characters', function () {
    $note = str_repeat('م', 500);

    regenerate($this, regenerableRequest(S::EntryWindowConfirmed), ['version' => null, 'context_note' => $note])->assertStatus(202);

    expect($this->publisher->published(AiJobType::Part2Solve)[0]['payload']['triggers'][0]['context_note'])->toBe($note);
});

it('lets only Port Authority Staff regenerate', function (Role $role) {
    $request = regenerableRequest(S::EntryWindowConfirmed);
    $url = "/api/v1/berthing-requests/{$request->id}/recommendation/regenerate";

    $this->postJson($url, ['version' => null])->assertUnauthorized();
    $this->actingAs(makeUserWithRole($role), 'web')->postJson($url, ['version' => null])->assertForbidden();

    expectNothingRequested($this, $request);
})->with(array_values(array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::PortStaff)));

it('answers 404 for an unknown request', function () {
    $this->actingAs($this->staff, 'web')
        ->postJson('/api/v1/berthing-requests/999999/recommendation/regenerate', ['version' => null])
        ->assertNotFound();
});
