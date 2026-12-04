<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Events\BerthingRequestStatusChanged;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestStatusHistory;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

/*
 * P3-G2: every status change goes through BerthingRequestTransitions: status, history row and audit row in one
 * transaction, illegal edges refused with 409 and audited after the rollback, the event only after the commit. The edge
 * table itself is checked pair by pair in tests/Unit/Modules/Berthing/BerthingRequestLifecycleTest.php.
 */

const ROUTE = 'POST /api/v1/test';

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();

    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->transitions = app(BerthingRequestTransitions::class);
    $this->received = collect();
    Event::listen(BerthingRequestStatusChanged::class, fn (BerthingRequestStatusChanged $event) => $this->received->push($event));
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function requestIn(S $status): BerthingRequest
{
    return BerthingRequest::factory()->create(['status' => $status])->refresh();
}

/**
 * @return array{history: int, audit: int}
 */
function transitionRows(): array
{
    return ['history' => BerthingRequestStatusHistory::query()->count(), 'audit' => AuditLog::query()->count()];
}

it('moves along an edge: status, new version, one history row, one audit row, and the event after the commit', function () {
    $request = requestIn(S::Submitted);
    $before = VersionToken::of($request);
    usleep(2000);

    $moved = $this->transitions->transition($request, S::NeedsRevision, $this->staff, ROUTE, '  Cargo quantity missing  ');

    $history = BerthingRequestStatusHistory::query()->sole();
    $audit = AuditLog::query()->sole();

    expect($moved->status)->toBe(S::NeedsRevision)
        ->and($request->refresh()->status)->toBe(S::NeedsRevision)
        ->and(VersionToken::of($moved))->not->toBe($before)
        ->and($history->from_status)->toBe(S::Submitted)
        ->and($history->to_status)->toBe(S::NeedsRevision)
        ->and($history->changed_by)->toBe($this->staff->id)
        ->and($history->note)->toBe('Cargo quantity missing')
        ->and($audit->action)->toBe(AuditLogAction::StatusChange)
        ->and($audit->entity_type)->toBe('berthing_requests')
        ->and($audit->entity_id)->toBe($request->id)
        ->and($audit->actor_id)->toBe($this->staff->id)
        ->and($audit->before_state)->toBe(['status' => 'SUBMITTED'])
        ->and($audit->after_state)->toEqual(['status' => 'NEEDS_REVISION', 'reason' => 'Cargo quantity missing'])
        ->and($this->received)->toHaveCount(1)
        ->and($this->received->first())->toMatchObject(['berthingRequestId' => $request->id, 'from' => S::Submitted, 'to' => S::NeedsRevision, 'actorId' => $this->staff->id]);
});

it('refuses a move SM-4 does not have with 409, writes nothing, sends no event, and audits the attempt', function (S $from, S $to) {
    $request = requestIn($from);
    $before = transitionRows();

    expect(fn () => $this->transitions->transition($request, $to, $this->staff, ROUTE, 'A reason'))
        ->toThrow(function (ApiProblemException $exception): void {
            expect($exception->getStatusCode())->toBe(409)
                ->and($exception->detail)->toBe(__('errors.berthing_requests.illegal_transition'));
        });

    $row = AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->sole();

    expect($request->refresh()->status)->toBe($from)
        ->and(BerthingRequestStatusHistory::query()->count())->toBe($before['history'])
        ->and(AuditLog::query()->count())->toBe($before['audit'] + 1)
        ->and($row->entity_type)->toBe('berthing_requests')
        ->and($row->entity_id)->toBe($request->id)
        ->and($row->actor_id)->toBe($this->staff->id)
        ->and($row->after_state)->toMatchArray(['route' => ROUTE, 'status' => 409, 'code' => 'CONFLICT', 'reason' => 'illegal_transition'])
        ->and($this->received)->toBeEmpty();
})->with([
    'revision straight to approval (Q3)' => [S::NeedsRevision, S::PreliminaryApproved],
    'revision straight to rejection (Q3)' => [S::NeedsRevision, S::Rejected],
    'cancel after preliminary approval' => [S::PreliminaryApproved, S::Cancelled],
    'out of a final status' => [S::Completed, S::Submitted],
    'to the same status' => [S::CustomsApproved, S::CustomsApproved],
]);

it('requires a reason where SM-4 and the FRs ask for one, and refuses a blank one', function (?string $reason) {
    $request = requestIn(S::Submitted);
    $before = transitionRows();

    expect(fn () => $this->transitions->transition($request, S::Rejected, $this->staff, ROUTE, $reason))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toBe(['reason' => ['errors.berthing_requests.reason_required']]);
        });

    expect($request->refresh()->status)->toBe(S::Submitted)
        ->and(transitionRows())->toBe($before)
        ->and($this->received)->toBeEmpty();
})->with(['no reason' => null, 'empty' => '', 'blank' => '   ']);

it('refuses a reason longer than the history note holds, and accepts exactly 500 characters', function () {
    expect(fn () => $this->transitions->transition(requestIn(S::Submitted), S::Rejected, $this->staff, ROUTE, str_repeat('é', 501)))
        ->toThrow(ValidationException::class);

    $moved = $this->transitions->transition(requestIn(S::Submitted), S::Rejected, $this->staff, ROUTE, str_repeat('é', 500));

    expect($moved->status)->toBe(S::Rejected)
        ->and(mb_strlen(BerthingRequestStatusHistory::query()->sole()->note))->toBe(500);
});

it('moves without a reason where none is needed, and keeps a reason that is given anyway', function () {
    $this->transitions->transition(requestIn(S::Submitted), S::PreliminaryApproved, $this->staff, ROUTE);
    $this->transitions->transition(requestIn(S::NeedsRevision), S::Submitted, $this->staff, ROUTE, 'Fixed the draft');

    expect(BerthingRequestStatusHistory::query()->orderBy('id')->pluck('note')->all())->toBe([null, 'Fixed the draft']);
});

it('records a system move with no actor', function () {
    $this->transitions->transition(requestIn(S::EntryWindowConfirmed), S::RecommendationGenerated, null, 'JOB part2.completed');

    expect(BerthingRequestStatusHistory::query()->sole()->changed_by)->toBeNull()
        ->and(AuditLog::query()->sole()->actor_id)->toBeNull()
        ->and($this->received->first()->actorId)->toBeNull();
});

it('audits the Port Admin safety exception as SAFETY_EXCEPTION in one row (Q10)', function () {
    $admin = makeUserWithRole(Role::PortGm);

    $this->transitions->transition(requestIn(S::PlanConfirmed), S::PlanCancelled, $admin, ROUTE, 'Fire on the quay', auditAs: AuditLogAction::SafetyException);

    $audit = AuditLog::query()->sole();

    expect($audit->action)->toBe(AuditLogAction::SafetyException)
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($audit->before_state)->toBe(['status' => 'PLAN_CONFIRMED'])
        ->and($audit->after_state)->toEqual(['status' => 'PLAN_CANCELLED', 'reason' => 'Fire on the quay']);
});

it('runs the extra write inside the same transaction, with the locked request', function () {
    $request = requestIn(S::PreliminaryApproved);
    $seen = null;

    $this->transitions->transition($request, S::CustomsApproved, $this->staff, ROUTE, alsoInTransaction: function (BerthingRequest $locked) use (&$seen): void {
        $seen = [DB::transactionLevel(), $locked->status];
    });

    // One level for the test, one for the service.
    expect($seen)->toBe([2, S::CustomsApproved]);
});

it('stores nothing and sends no event when the extra write fails (P3-I2 run row)', function () {
    $request = requestIn(S::PreliminaryApproved);
    $before = transitionRows();

    expect(fn () => $this->transitions->transition($request, S::CustomsApproved, $this->staff, ROUTE, alsoInTransaction: function (): void {
        throw new RuntimeException('run row failed');
    }))->toThrow(RuntimeException::class, 'run row failed');

    expect($request->refresh()->status)->toBe(S::PreliminaryApproved)
        ->and(transitionRows())->toBe($before)
        ->and($this->received)->toBeEmpty();
});

it('checks the edge against the stored status, not a stale copy of the request', function () {
    $stale = requestIn(S::Submitted);
    $this->transitions->transition(BerthingRequest::query()->findOrFail($stale->id), S::Rejected, $this->staff, ROUTE, 'Duplicate call');

    expect(fn () => $this->transitions->transition($stale, S::PreliminaryApproved, $this->staff, ROUTE))
        ->toThrow(ApiProblemException::class);

    expect($stale->refresh()->status)->toBe(S::Rejected)
        ->and(BerthingRequestStatusHistory::query()->count())->toBe(1);
});
