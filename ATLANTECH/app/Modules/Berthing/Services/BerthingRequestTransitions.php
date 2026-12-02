<?php

namespace App\Modules\Berthing\Services;

use App\Modules\Access\Models\User;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Events\BerthingRequestStatusChanged;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestStatusHistory;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * The life cycle of a berthing request (SM-4) and the only writer of its status and status history (FR-BR-10, FR-BR-11,
 * DEC-02). The edges and the reason rule are on `BerthingRequestStatus`; this class applies them.
 */
class BerthingRequestTransitions
{
    /**
     * `berthing_request_status_histories.note` is VARCHAR(500).
     */
    private const int REASON_MAX_LENGTH = 500;

    public function __construct(private readonly AuditService $audit) {}

    /**
     * The first history row of a new request: from nothing to `SUBMITTED`.
     *
     * @throws LogicException Without an open transaction, or for a request that is not `SUBMITTED`.
     */
    public function recordCreation(BerthingRequest $request, User $actor): BerthingRequestStatusHistory
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The history row is written in the same transaction as the request.');
        }

        if ($request->status !== BerthingRequestStatus::Submitted) {
            throw new LogicException('A new berthing request starts as SUBMITTED.');
        }

        return $request->berthingRequestStatusHistories()->create([
            'from_status' => null,
            'to_status' => BerthingRequestStatus::Submitted,
            'changed_by' => $actor->id,
            'changed_at' => now(),
        ]);
    }

    /**
     * Move a request to `$to` along an SM-4 edge. One transaction locks the row, checks the edge against the stored status,
     * saves the status (new version token), writes the history row and one audit row, then runs `$alsoInTransaction`
     * (P3-I2 creates the run row there). If any of it fails, nothing is stored. Call it with no transaction of your own
     * open: a refusal is audited after the rollback, and an outer transaction would roll that row back too.
     *
     * The caller checks everything else first: the role, the licence mode, the version token, and the action's own rules
     * (for example net tonnage at preliminary approval, P3-G3). The `$request` passed in is not refreshed; use the result.
     *
     * @param  ?User  $actor  Null for a system transition (a worker's result, P4-K1): `changed_by` and the audit actor are null.
     * @param  string  $route  What asked for the move, for the audit row of a refusal: `POST /api/v1/...` or a job name.
     * @param  ?Closure(BerthingRequest): void  $alsoInTransaction  Runs after the history and audit rows, inside the transaction.
     * @param  AuditLogAction  $auditAs  `SafetyException` for the Port Admin safety exception (FR-PL-07, Q10).
     *
     * @throws ValidationException 422 `errors.berthing_requests.reason_required`, or a reason longer than 500 characters.
     * @throws ApiProblemException 409 CONFLICT `errors.berthing_requests.illegal_transition` when SM-4 has no such edge.
     */
    public function transition(
        BerthingRequest $request,
        BerthingRequestStatus $to,
        ?User $actor,
        string $route,
        ?string $reason = null,
        ?Closure $alsoInTransaction = null,
        AuditLogAction $auditAs = AuditLogAction::StatusChange,
    ): BerthingRequest {
        $reason = $this->normaliseReason($reason);

        $outcome = $this->audit->transaction(function () use ($request, $to, $actor, $reason, $alsoInTransaction, $auditAs): BerthingRequest|BerthingRequestStatus {
            $locked = BerthingRequest::query()->lockForUpdate()->findOrFail($request->getKey());
            $from = $locked->status;

            if (! $from->canMoveTo($to)) {
                return $from;
            }

            if ($reason === null && $from->requiresReason($to)) {
                throw ValidationException::withMessages(['reason' => 'errors.berthing_requests.reason_required']);
            }

            BerthingRequest::changingStatus(fn (): bool => $locked->forceFill(['status' => $to])->save());

            $locked->berthingRequestStatusHistories()->create([
                'from_status' => $from,
                'to_status' => $to,
                'changed_by' => $actor?->id,
                'changed_at' => now(),
                'note' => $reason,
            ]);

            $this->audit->record($auditAs, $locked->getTable(), $locked->id, $actor?->id,
                ['status' => $from->value],
                ['status' => $to->value, 'reason' => $reason],
            );

            if ($alsoInTransaction !== null) {
                $alsoInTransaction($locked);
            }

            BerthingRequestStatusChanged::dispatch($locked->id, $from, $to, $actor?->id);

            return $locked;
        });

        if ($outcome instanceof BerthingRequestStatus) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, 'illegal_transition', $actor?->id, $actor?->username, $request->getTable(), $request->getKey());

            throw ApiProblemException::conflict('errors.berthing_requests.illegal_transition');
        }

        return $outcome;
    }

    /**
     * An empty or blank reason is no reason.
     *
     * @throws ValidationException 422 for a reason that does not fit the history note.
     */
    private function normaliseReason(?string $reason): ?string
    {
        $reason = $reason === null ? null : trim($reason);

        if ($reason === '' || $reason === null) {
            return null;
        }

        if (mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            throw ValidationException::withMessages(['reason' => 'errors.berthing_requests.reason_too_long']);
        }

        return $reason;
    }
}
