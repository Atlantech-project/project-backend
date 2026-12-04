<?php

namespace App\Modules\Berthing\Services;

use App\Modules\Access\Models\User;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Validation\ValidationException;

/**
 * The review decisions on a berthing request (P3-G3, FR-BR-05 to FR-BR-09): preliminary approval, return, resubmit,
 * reject and cancel. This class checks the version, the current status and the decision's own rules; the move itself,
 * its history row and its audit row are `BerthingRequestTransitions` (P3-G2), in the same transaction.
 */
class BerthingRequestDecisions
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly BerthingRequestTransitions $transitions,
    ) {}

    /**
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT when the status does not allow the decision.
     * @throws ValidationException 422 when preliminary approval lacks the vessel's net tonnage or moulded depth.
     */
    public function decide(BerthingRequest $request, BerthingRequestStatus $to, string $version, User $actor, string $route, ?string $reason = null): BerthingRequest
    {
        $outcome = $this->audit->transaction(function () use ($request, $to, $version, $actor, $route, $reason): ?BerthingRequest {
            // The vessel first, as every write of a request: its particulars cannot change while the decision is made.
            $vessel = Vessel::query()->sharedLock()->findOrFail($request->vessel_id);
            $locked = VersionToken::lockAndAssert($request, $version);

            // Checked here so that a refusal is never raised, and audited, inside this transaction.
            if (! $locked->status->canMoveTo($to)) {
                return null;
            }

            if ($to === BerthingRequestStatus::PreliminaryApproved) {
                $this->assertVesselComplete($vessel);
            }

            return $this->transitions->transition($locked, $to, $actor, $route, $reason);
        });

        if ($outcome === null) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, 'illegal_transition', $actor->id, $actor->username, $request->getTable(), $request->id);

            throw ApiProblemException::conflict('errors.berthing_requests.illegal_transition');
        }

        return $outcome;
    }

    /**
     * Net tonnage and moulded depth are required at preliminary approval (Coding Notes, vessel comment). Staff enter them
     * with `PUT /vessels/{vessel}`.
     *
     * @throws ValidationException
     */
    private function assertVesselComplete(Vessel $vessel): void
    {
        $errors = [];

        if ($vessel->net_tonnage === null) {
            $errors['vessel.net_tonnage'] = 'errors.berthing_requests.net_tonnage_required';
        }

        if ($vessel->moulded_depth === null) {
            $errors['vessel.moulded_depth'] = 'errors.berthing_requests.moulded_depth_required';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
