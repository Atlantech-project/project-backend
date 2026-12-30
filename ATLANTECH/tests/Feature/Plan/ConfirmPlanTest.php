<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\User;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Tugboat;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Realtime\Sse\SseEventStore;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Recommendation\Models\RecommendationReview;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;

/*
 * P4-L1: POST /api/v1/berthing-requests/{id}/recommendation/confirm (FR-PL-01 to FR-PL-03, SM-5, DEC-32, CT-05). The locks are
 * proven in ConfirmPlanConcurrencyTest. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    Redis::connection()->del(config('realtime.stream_key'));
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    usePortProfile();
    $this->staff = makeUserWithRole(Role::PortStaff);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * @param  array<string, mixed>  $body  Replaces the valid body member by member.
 */
function confirmPlan(Recommendation $version, ?RecommendationOption $option, array $body = [], ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? test()->staff, 'web')->postJson("/api/v1/berthing-requests/{$version->berthing_request_id}/recommendation/confirm", [
        'version' => VersionToken::of($version),
        'recommendation_option_id' => $option?->id,
        ...$body,
    ]);
}

/**
 * Nothing of a confirmation was stored, and the refusal has its audit row.
 */
function expectNothingBooked(Recommendation $version, string $code, string $reason): void
{
    $rejected = AuditLog::query()->where('action', 'REJECTED_ATTEMPT')->sole();

    expect(OperationalPlan::query()->where('berthing_request_id', $version->berthing_request_id)->count())->toBe(0)
        ->and($version->fresh()->status)->toBe($version->status)
        ->and(AuditLog::query()->whereIn('entity_type', ['operational_plans', 'plan_components', 'recommendations'])->count())->toBe(0)
        ->and($rejected->entity_type)->toBe('berthing_requests')
        ->and($rejected->entity_id)->toBe($version->berthing_request_id)
        ->and($rejected->actor_id)->toBe(test()->staff->id)
        ->and($rejected->after_state)->toMatchArray([
            'route' => "POST /api/v1/berthing-requests/{$version->berthing_request_id}/recommendation/confirm",
            'status' => 409, 'code' => $code, 'reason' => $reason,
        ])
        ->and(app(SseEventStore::class)->wait('0-0', 10))->toBe([]);
}

it('confirms an option: the plan, its reserved components, the version, the request, the audit and the events', function () {
    $version = recommendedRequest($this->staff);
    $tugs = [rosteredTug(), rosteredTug()];
    confirmableOption($version, 1);
    $option = confirmableOption($version, 2, [], $tugs);

    $response = confirmPlan($version, $option)->assertOk();
    $plan = OperationalPlan::query()->sole();

    $response->assertJson([
        'id' => $plan->id, 'version' => VersionToken::of($plan), 'status' => 'CONFIRMED',
        'berthing_request_id' => $version->berthing_request_id, 'recommendation_id' => $version->id,
        'recommendation_option_id' => $option->id, 'confirmed_by' => $this->staff->id,
    ]);
    $job = ['planned_start' => '2027-03-10T08:00:00.000000Z', 'planned_end' => '2027-03-10T09:30:00.000000Z', 'reservation_state' => 'RESERVED'];
    $none = ['berth_id' => null, 'tugboat_id' => null, 'terminal_id' => null];
    expect(array_map(fn (array $component): array => array_diff_key($component, ['id' => null]), $response->json('components')))->toEqual([
        ['component_type' => 'BERTH', ...$none, 'berth_id' => $option->berth_id, ...$job, 'planned_end' => '2027-03-10T16:00:00.000000Z'],
        ['component_type' => 'PILOT', ...$none, ...$job],
        ['component_type' => 'TUG', ...$none, 'tugboat_id' => $tugs[0]->id, ...$job],
        ['component_type' => 'TUG', ...$none, 'tugboat_id' => $tugs[1]->id, ...$job],
    ]);

    $request = BerthingRequest::query()->findOrFail($version->berthing_request_id);
    $history = $request->berthingRequestStatusHistories()->sole();
    expect($request->status)->toBe(BerthingRequestStatus::PlanConfirmed)
        ->and($history->to_status)->toBe(BerthingRequestStatus::PlanConfirmed)
        ->and($history->changed_by)->toBe($this->staff->id)
        ->and($version->fresh()->status)->toBe(RecommendationStatus::Confirmed)
        ->and(PlanComponent::query()->whereNotNull('assigned_user_id')->count())->toBe(0);

    $audit = AuditLog::query()->orderBy('id')->get();
    expect($audit->map(fn (AuditLog $row): string => "{$row->action->value} {$row->entity_type}")->countBy()->all())->toEqual([
        'STATUS_CHANGE berthing_requests' => 1, 'CREATE operational_plans' => 1, 'CREATE plan_components' => 4, 'STATUS_CHANGE recommendations' => 1,
    ])
        ->and($audit->pluck('actor_id')->unique()->all())->toBe([$this->staff->id])
        ->and($audit->firstWhere('entity_type', 'recommendations')->after_state)->toBe(['status' => 'CONFIRMED']);

    $events = collect(app(SseEventStore::class)->wait('0-0', 10))
        ->mapWithKeys(fn ($entry): array => [$entry->event => array_diff_key(json_decode($entry->data, true), ['at' => null])])->all();
    expect($events)->toEqual([
        'REQUEST_STATUS_CHANGED' => ['entity' => 'berthing_request', 'id' => $request->id, 'status' => 'PLAN_CONFIRMED'],
        'PLAN_CONFIRMED' => ['entity' => 'operational_plan', 'id' => $plan->id, 'berthing_request_id' => $request->id],
    ]);
});

it('gives the components the berth stay when the solver gave no job intervals', function () {
    $version = recommendedRequest($this->staff);
    $option = confirmableOption($version, 1, ['pilot_start' => null, 'pilot_end' => null]);
    DB::table('recommendation_option_tugs')->where('option_id', $option->id)->update(['planned_start' => null, 'planned_end' => null]);

    confirmPlan($version, $option)->assertOk();

    expect(PlanComponent::query()->get()->map(fn (PlanComponent $component): string => $component->planned_end->format('H:i'))->unique()->all())->toBe(['16:00']);
});

it('adds the yard part only for a container ship at a container terminal', function (string $vesselType, string $terminalType, bool $hasYardPart) {
    $version = recommendedRequest($this->staff, $vesselType, $terminalType);

    confirmPlan($version, confirmableOption($version))->assertOk();

    expect(PlanComponent::query()->where('component_type', 'TERMINAL_OPS')->pluck('terminal_id')->all())->toBe($hasYardPart ? [$version->terminal_id] : []);
})->with([
    ['CONTAINER', 'CONTAINER', true],
    ['CONTAINER', 'NON_CONTAINER', false],
    ['BULK_CARRIER', 'CONTAINER', false],
]);

it('confirms a version that staff modified', function () {
    $version = recommendedRequest($this->staff);
    $version->forceFill(['status' => RecommendationStatus::ModifiedByStaff])->save();

    confirmPlan($version->refresh(), confirmableOption($version))->assertOk();

    expect($version->fresh()->status)->toBe(RecommendationStatus::Confirmed);
});

it('refuses a version that is not the current one', function () {
    $old = recommendedRequest($this->staff);
    $option = confirmableOption($old);
    $old->forceFill(['status' => RecommendationStatus::Replaced])->save();
    $new = Recommendation::factory()->create([
        'berthing_request_id' => $old->berthing_request_id, 'terminal_id' => $old->terminal_id, 'entry_window_proposal_id' => $old->entry_window_proposal_id,
    ])->refresh();

    confirmPlan($old->refresh(), $option)->assertStatus(409)
        ->assertJsonPath('code', 'VERSION_CONFLICT')
        ->assertJsonPath('current', ['id' => $new->id, 'version' => VersionToken::of($new)]);

    expectNothingBooked($new, 'VERSION_CONFLICT', 'stale_version');
});

it('refuses the newest version when it can no longer be acted on', function (string $status) {
    $version = recommendedRequest($this->staff);
    $version->forceFill(['status' => $status])->save();

    confirmPlan($version->refresh(), confirmableOption($version))->assertStatus(409)->assertJsonPath('message_key', 'errors.recommendations.not_confirmable');

    expectNothingBooked($version, 'CONFLICT', 'not_confirmable');
})->with(['REPLACED', 'INVALIDATED', 'REJECTED', 'CONFIRMED']);

it('refuses a version that this user has not read, also when a colleague has', function () {
    $version = recommendedRequest(null);
    RecommendationReview::factory()->create(['recommendation_id' => $version->id, 'user_id' => makeUserWithRole(Role::PortStaff)->id]);

    confirmPlan($version, confirmableOption($version))->assertStatus(409)
        ->assertJsonPath('code', 'CONFLICT')->assertJsonPath('message_key', 'errors.recommendations.not_reviewed');

    expectNothingBooked($version, 'CONFLICT', 'not_reviewed');
});

it('counts reading the recommendation as the review', function () {
    $version = recommendedRequest(null);
    $option = confirmableOption($version);

    $shown = $this->actingAs($this->staff, 'web')->getJson("/api/v1/berthing-requests/{$version->berthing_request_id}/recommendation")->assertOk();

    confirmPlan($version, null, ['version' => $shown->json('version'), 'recommendation_option_id' => $shown->json('options.0.id')])->assertOk()
        ->assertJsonPath('recommendation_option_id', $option->id);
});

it('refuses a request that does not wait for a confirmation', function (BerthingRequestStatus $status) {
    $version = recommendedRequest($this->staff);
    DB::table('berthing_requests')->where('id', $version->berthing_request_id)->update(['status' => $status]);
    $key = $status === BerthingRequestStatus::PlanConfirmed ? 'errors.recommendations.plan_confirmed' : 'errors.berthing_requests.illegal_transition';

    confirmPlan($version, confirmableOption($version))->assertStatus(409)->assertJsonPath('code', 'CONFLICT')->assertJsonPath('message_key', $key);

    expectNothingBooked($version, 'CONFLICT', str($key)->afterLast('.')->toString());
})->with(array_filter(BerthingRequestStatus::cases(), fn (BerthingRequestStatus $status): bool => $status !== BerthingRequestStatus::RecommendationGenerated));

it('answers a stale version before a confirmed plan, and a request without any version (FR-GL-01)', function () {
    $version = recommendedRequest($this->staff);
    $option = confirmableOption($version);
    confirmPlan($version, $option)->assertOk();

    // The confirmation changed the version, so a colleague who still shows the old one is told to reload.
    confirmPlan($version, $option)->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT')->assertJsonPath('current.id', $version->id);

    $unsolved = BerthingRequest::factory()->create();
    $this->postJson("/api/v1/berthing-requests/{$unsolved->id}/recommendation/confirm", ['version' => VersionToken::of($version), 'recommendation_option_id' => $option->id])
        ->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT')->assertJsonPath('current', ['id' => null, 'version' => null]);
});

it('refuses an option without a pilot, and one whose start has passed', function () {
    $version = recommendedRequest($this->staff);

    confirmPlan($version, confirmableOption($version, 1, ['pilot_user_id' => null, 'pilot_start' => null, 'pilot_end' => null]))
        ->assertStatus(409)->assertJsonPath('message_key', 'errors.recommendations.option_incomplete');

    $late = confirmableOption($version, 2);
    $this->travelTo('2027-03-10 08:00:01');
    confirmPlan($version, $late)->assertStatus(409)->assertJsonPath('message_key', 'errors.recommendations.option_expired');

    expect(OperationalPlan::query()->count())->toBe(0);
});

it('answers 422 for an option of another version, of another request, or that does not exist', function () {
    $version = recommendedRequest($this->staff);
    confirmableOption($version);
    $foreign = confirmableOption(recommendedRequest($this->staff));
    $old = Recommendation::factory()->create([
        'berthing_request_id' => $version->berthing_request_id, 'terminal_id' => $version->terminal_id,
        'entry_window_proposal_id' => $version->entry_window_proposal_id, 'status' => 'REPLACED',
    ]);

    foreach ([$foreign->id, confirmableOption($old)->id, 999_999_999] as $optionId) {
        confirmPlan($version, null, ['recommendation_option_id' => $optionId])->assertStatus(422)
            ->assertJsonPath('errors.recommendation_option_id', ['errors.recommendations.option_not_in_version']);
    }

    expect(OperationalPlan::query()->count())->toBe(0);
});

it('refuses with every resource that was taken meanwhile, and does not say by whom', function () {
    $first = recommendedRequest($this->staff);
    $firstOption = confirmableOption($first);
    $tug = Tugboat::query()->sole();
    confirmPlan($first, $firstOption)->assertOk();
    AuditLog::query()->toBase()->delete();
    Redis::connection()->del(config('realtime.stream_key'));

    $second = recommendedRequest($this->staff);
    $clash = confirmableOption($second, 1, ['berth_id' => $firstOption->berth_id, 'pilot_user_id' => $firstOption->pilot_user_id], [$tug]);

    $response = confirmPlan($second, $clash)->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_UNAVAILABLE')
        ->assertJsonPath('message_key', 'errors.resource_unavailable')
        ->assertJsonPath('resources', [
            ['type' => 'BERTH', 'id' => $firstOption->berth_id],
            ['type' => 'TUG', 'id' => $tug->id],
            ['type' => 'PILOT', 'id' => $firstOption->pilot_user_id],
        ]);

    expect(array_keys($response->json()))->toEqualCanonicalizing(['type', 'title', 'status', 'code', 'message_key', 'detail', 'resources']);
    expectNothingBooked($second, 'RESOURCE_UNAVAILABLE', 'resource_unavailable');
});

it('books the same tug and pilot for two jobs that follow each other', function () {
    [$tug, $pilot] = [rosteredTug(), rosteredPilot()];
    $first = recommendedRequest($this->staff);
    $second = recommendedRequest($this->staff);
    $morning = confirmableOption($first, 1, ['pilot_user_id' => $pilot->user_id], [$tug]);
    $next = confirmableOption($second, 1, ['pilot_user_id' => $pilot->user_id, 'planned_start' => '2027-03-10 09:30:00', 'pilot_start' => '2027-03-10 09:30:00', 'pilot_end' => '2027-03-10 11:00:00'], [$tug]);
    DB::table('recommendation_option_tugs')->where('option_id', $next->id)->update(['planned_start' => '2027-03-10 09:30:00', 'planned_end' => '2027-03-10 11:00:00']);

    confirmPlan($first, $morning)->assertOk();
    confirmPlan($second, $next)->assertOk();

    expect(PlanComponent::query()->where('tugboat_id', $tug->id)->count())->toBe(2);
});

it('stores nothing and announces nothing when the last write fails', function () {
    $version = recommendedRequest($this->staff);
    $option = confirmableOption($version);
    // The version is the last row written: its audit row fails.
    $this->mock(AuditService::class)->makePartial()->shouldReceive('record')
        ->withArgs(fn (mixed $action, string $entityType): bool => $entityType === 'recommendations')->andThrow(new RuntimeException('disk full'));

    confirmPlan($version, $option)->assertStatus(500);

    expect(OperationalPlan::query()->count())->toBe(0)
        ->and(PlanComponent::query()->count())->toBe(0)
        ->and($version->fresh()->status)->toBe(RecommendationStatus::PendingReview)
        ->and(BerthingRequest::query()->find($version->berthing_request_id)->status)->toBe(BerthingRequestStatus::RecommendationGenerated)
        ->and(app(SseEventStore::class)->wait('0-0', 10))->toBe([]);
});

it('refuses a guest with 401 and every other role with 403', function () {
    $version = recommendedRequest($this->staff);
    $option = confirmableOption($version);

    $this->postJson("/api/v1/berthing-requests/{$version->berthing_request_id}/recommendation/confirm", [])->assertStatus(401);

    foreach (array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::PortStaff) as $role) {
        confirmPlan($version, $option, [], makeUserWithRole($role))->assertStatus(403);
    }

    expect(OperationalPlan::query()->count())->toBe(0);
});

it('answers 404 for an unknown request and 422 for a bad body', function () {
    $version = recommendedRequest($this->staff);
    $option = confirmableOption($version);

    $this->actingAs($this->staff, 'web')->postJson('/api/v1/berthing-requests/999999999/recommendation/confirm', [])->assertStatus(404);
    confirmPlan($version, $option, ['version' => null, 'recommendation_option_id' => null])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['version', 'recommendation_option_id']]);
    confirmPlan($version, $option, ['version' => 'yesterday', 'recommendation_option_id' => 'first'])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['version', 'recommendation_option_id']]);
});

it('matches the OperationalPlan schema of the OpenAPI file', function () {
    $version = recommendedRequest($this->staff);

    $body = confirmPlan($version, confirmableOption($version))->assertOk()->json();
    $schema = Yaml::parseFile(base_path('openapi/port-api.yaml'))['components']['schemas']['OperationalPlan'];

    expect(array_keys($body))->toEqualCanonicalizing($schema['required'])
        ->and(array_keys($body['components'][0]))->toEqualCanonicalizing($schema['properties']['components']['items']['required']);
});
