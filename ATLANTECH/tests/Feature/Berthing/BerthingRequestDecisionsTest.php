<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;

/*
 * P3-G3 review decisions (FR-BR-05 to FR-BR-09, SM-4): each from every status, the mandatory reasons, the vessel data
 * preliminary approval needs, resubmit by the creator only, the version, the roles, and the timeline of one request.
 * Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->vessel = Vessel::factory()->create(['net_tonnage' => 5000, 'moulded_depth' => 20]);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function reviewable(mixed $test, BerthingRequestStatus $status = BerthingRequestStatus::Submitted, array $attributes = []): BerthingRequest
{
    return BerthingRequest::factory()->create([
        'vessel_id' => $test->vessel->id,
        'submitted_by' => $test->staff->id,
        'status' => $status,
        ...$attributes,
    ])->fresh();
}

function decisionUrl(BerthingRequest $request, string $decision): string
{
    return "/api/v1/berthing-requests/{$request->id}/{$decision}";
}

/**
 * @return array<string, mixed>
 */
function decisionBody(BerthingRequest $request, string $decision): array
{
    return [
        'version' => VersionToken::of($request),
        ...(in_array($decision, ['return', 'reject', 'cancel'], true) ? ['reason' => 'Because of the papers'] : []),
    ];
}

it('moves a request only from the statuses SM-4 allows, and writes nothing otherwise', function (string $decision, array $from, BerthingRequestStatus $to) {
    $this->actingAs($this->staff, 'web');

    foreach (BerthingRequestStatus::cases() as $status) {
        $request = reviewable($this, $status, ['vessel_id' => Vessel::factory()->create(['net_tonnage' => 5000, 'moulded_depth' => 20])->id]);
        $response = $this->postJson(decisionUrl($request, $decision), decisionBody($request, $decision));

        if (in_array($status, $from, true)) {
            $response->assertOk()->assertJsonPath('status', $to->value);
        } else {
            $response->assertConflict()->assertJsonPath('code', 'CONFLICT');
            expect($request->fresh()->status)->toBe($status);
        }
    }

    expect(AuditLog::query()->where('action', AuditLogAction::StatusChange)->count())->toBe(count($from))
        ->and(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->count())->toBe(count(BerthingRequestStatus::cases()) - count($from));
})->with([
    'preliminary approval' => ['preliminary-approval', [BerthingRequestStatus::Submitted], BerthingRequestStatus::PreliminaryApproved],
    'return' => ['return', [BerthingRequestStatus::Submitted], BerthingRequestStatus::NeedsRevision],
    'resubmit' => ['resubmit', [BerthingRequestStatus::NeedsRevision], BerthingRequestStatus::Submitted],
    'reject' => ['reject', [BerthingRequestStatus::Submitted], BerthingRequestStatus::Rejected],
    'cancel' => ['cancel', [BerthingRequestStatus::Submitted, BerthingRequestStatus::NeedsRevision], BerthingRequestStatus::Cancelled],
]);

it('needs a reason to return, reject and cancel', function (string $decision, mixed $reason) {
    $request = reviewable($this);

    $this->actingAs($this->staff, 'web')
        ->postJson(decisionUrl($request, $decision), ['version' => VersionToken::of($request), 'reason' => $reason])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['reason']]);

    expect($request->fresh()->status)->toBe(BerthingRequestStatus::Submitted);
})->with(['return', 'reject', 'cancel'])->with([
    'missing' => [null],
    'blank' => ['   '],
    'too long' => [str_repeat('a', 501)],
]);

it('refuses preliminary approval while the vessel lacks net tonnage or moulded depth', function (array $vessel, array $fields) {
    $this->vessel->forceFill($vessel)->save();
    $request = reviewable($this);

    $response = $this->actingAs($this->staff, 'web')
        ->postJson(decisionUrl($request, 'preliminary-approval'), ['version' => VersionToken::of($request)])
        ->assertUnprocessable();

    expect(array_keys($response->json('errors')))->toBe($fields)
        ->and($response->json('errors')[$fields[0]][0])->toStartWith('errors.berthing_requests.')
        ->and($request->fresh()->status)->toBe(BerthingRequestStatus::Submitted);
})->with([
    'no net tonnage' => [['net_tonnage' => null], ['vessel.net_tonnage']],
    'no moulded depth' => [['moulded_depth' => null], ['vessel.moulded_depth']],
    'neither' => [['net_tonnage' => null, 'moulded_depth' => null], ['vessel.net_tonnage', 'vessel.moulded_depth']],
]);

it('keeps the timeline with who, when and why, and returns it with one request only', function () {
    $request = reviewable($this);
    $this->actingAs($this->staff, 'web');

    $returned = $this->postJson(decisionUrl($request, 'return'), ['version' => VersionToken::of($request), 'reason' => 'Wrong terminal'])->assertOk();

    expect($returned->json('version'))->not->toBe(VersionToken::of($request));

    $this->postJson(decisionUrl($request, 'resubmit'), ['version' => $returned->json('version')])->assertOk();

    $history = $this->getJson("/api/v1/berthing-requests/{$request->id}")->assertOk()->json('status_history');

    expect($history)->toHaveCount(2)
        ->and($history[0]['from_status'])->toBe('SUBMITTED')
        ->and($history[0]['to_status'])->toBe('NEEDS_REVISION')
        ->and($history[0]['note'])->toBe('Wrong terminal')
        ->and($history[0]['changed_by'])->toBe(['id' => $this->staff->id, 'name' => $this->staff->name])
        ->and($history[0]['changed_at'])->not->toBeNull()
        ->and($history[1]['to_status'])->toBe('SUBMITTED')
        ->and($history[1]['note'])->toBeNull();

    expect($this->getJson('/api/v1/berthing-requests')->assertOk()->json('data.0'))->not->toHaveKey('status_history');
});

it('lets only the creator resubmit', function () {
    $request = reviewable($this, BerthingRequestStatus::NeedsRevision);
    $other = makeUserWithRole(Role::PortStaff);

    $this->actingAs($other, 'web')->postJson(decisionUrl($request, 'resubmit'), ['version' => VersionToken::of($request)])->assertForbidden();

    expect($request->fresh()->status)->toBe(BerthingRequestStatus::NeedsRevision)
        ->and(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->count())->toBe(1);

    $this->actingAs($this->staff, 'web')->postJson(decisionUrl($request, 'resubmit'), ['version' => VersionToken::of($request)])->assertOk();
});

it('refuses a stale version with 409 and changes nothing', function (string $decision) {
    $request = reviewable($this, $decision === 'resubmit' ? BerthingRequestStatus::NeedsRevision : BerthingRequestStatus::Submitted);

    $this->actingAs($this->staff, 'web')
        ->postJson(decisionUrl($request, $decision), [...decisionBody($request, $decision), 'version' => '2000-01-01T00:00:00.000000Z'])
        ->assertConflict()
        ->assertJsonPath('code', 'VERSION_CONFLICT');

    expect($request->fresh()->status)->toBe($request->status);
})->with(['preliminary-approval', 'return', 'resubmit', 'reject', 'cancel']);

it('lets only Port Authority Staff decide', function (string $decision) {
    $request = reviewable($this);

    $this->postJson(decisionUrl($request, $decision), decisionBody($request, $decision))->assertUnauthorized();
    $this->actingAs(makeUserWithRole(Role::PortGm), 'web')
        ->postJson(decisionUrl($request, $decision), decisionBody($request, $decision))
        ->assertForbidden();

    expect($request->fresh()->status)->toBe(BerthingRequestStatus::Submitted);
})->with(['preliminary-approval', 'return', 'reject', 'cancel']);
