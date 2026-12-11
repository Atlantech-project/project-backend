<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\Access\Models\User;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Support\ManifestCompletenessCheck;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Validation\ValidationException;

/**
 * Customs approval (P3-I7, FR-EW-01, FR-EW-02, SM-4): `PRELIMINARY_APPROVED` → `CUSTOMS_APPROVED` and a QUEUED Part 1 run
 * whose C-01 job is sent after commit (AIBD-001, CT-09). Here and not in Berthing, which may not use `Part1RunQueue`.
 */
class CustomsApproval
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly BerthingRequestTransitions $transitions,
        private readonly Part1RunQueue $part1Runs,
        private readonly ManifestCompletenessCheck $manifest,
    ) {}

    /**
     * One transaction: the version, the status edge and the manifest gate under the request lock, then the move, its
     * history and audit rows, and the run with its dispatch. A 409 for the status is audited after the rollback; the 422
     * of the gate is not (P3-I7 Q6).
     *
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     * @return array{request: BerthingRequest, run: Part1Run}
     *
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT when the request is not `PRELIMINARY_APPROVED`.
     * @throws ValidationException 422 `errors.berthing_requests.manifest_incomplete` (P3-H8).
     */
    public function approve(BerthingRequest $request, string $version, User $actor, string $route): array
    {
        $outcome = $this->audit->transaction(function () use ($request, $version, $actor, $route): ?array {
            // The vessel first, as every write of a request (BerthingRequestDecisions).
            Vessel::query()->sharedLock()->findOrFail($request->vessel_id);
            $locked = VersionToken::lockAndAssert($request, $version);

            // From PRELIMINARY_APPROVED only (FR-EW-01): `canMoveTo()` would also let ENTRY_WINDOW_CONFIRMED through, which
            // is the reopen edge (P4-J4, with a reason and REOPEN). Checked before the gate: another status gets 409 whatever
            // its manifest.
            if ($locked->status !== BerthingRequestStatus::PreliminaryApproved) {
                return null;
            }

            $this->manifest->assertComplete($locked->id);

            $run = null;
            $approved = $this->transitions->transition(
                $locked,
                BerthingRequestStatus::CustomsApproved,
                $actor,
                $route,
                alsoInTransaction: function (BerthingRequest $moved) use ($actor, &$run): void {
                    $run = $this->part1Runs->queue($moved, Part1RunReason::CustomsApproval, $actor);
                },
            );

            return ['request' => $approved, 'run' => $run];
        });

        if ($outcome === null) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, 'illegal_transition', $actor->id, $actor->username, $request->getTable(), $request->id);

            throw ApiProblemException::conflict('errors.berthing_requests.illegal_transition');
        }

        return $outcome;
    }
}
