<?php

namespace App\Modules\Berthing\Enums;

/**
 * `berthing_request_status_histories.from_status`, `berthing_request_status_histories.to_status`, `berthing_requests.status`.
 *
 * The life cycle is SM-4 (`uml/ATLANTECH_State_Diagrams.md:126-193`). Only `BerthingRequestTransitions` moves a request
 * between statuses (P3-G2); these methods are the rules it applies.
 */
enum BerthingRequestStatus: string
{
    case Submitted = 'SUBMITTED';
    case NeedsRevision = 'NEEDS_REVISION';
    case PreliminaryApproved = 'PRELIMINARY_APPROVED';
    case CustomsApproved = 'CUSTOMS_APPROVED';
    case EntryWindowConfirmed = 'ENTRY_WINDOW_CONFIRMED';
    case RecommendationGenerated = 'RECOMMENDATION_GENERATED';
    case PlanConfirmed = 'PLAN_CONFIRMED';
    case PlanCancelled = 'PLAN_CANCELLED';
    case Completed = 'COMPLETED';
    case Rejected = 'REJECTED';
    case Cancelled = 'CANCELLED';

    /**
     * The statuses SM-4 allows from this one. From `NEEDS_REVISION` only resubmit or cancel: the request is resubmitted
     * before a reviewer approves or rejects it (P3-G2 Q3; FR-BR-11 lists two more edges and is to be corrected).
     * The entry window is reopened while no plan is confirmed, so also from `RECOMMENDATION_GENERATED` (FR-EW-14, P4-J4 Q1).
     * `PLAN_CANCELLED` leads back to `ENTRY_WINDOW_CONFIRMED` when the call continues; otherwise it stays there.
     *
     * @return list<self>
     */
    public function allowedTargets(): array
    {
        return match ($this) {
            self::Submitted => [self::PreliminaryApproved, self::NeedsRevision, self::Rejected, self::Cancelled],
            self::NeedsRevision => [self::Submitted, self::Cancelled],
            self::PreliminaryApproved => [self::CustomsApproved],
            self::CustomsApproved => [self::EntryWindowConfirmed],
            self::EntryWindowConfirmed => [self::CustomsApproved, self::RecommendationGenerated],
            self::RecommendationGenerated => [self::PlanConfirmed, self::CustomsApproved],
            self::PlanConfirmed => [self::PlanCancelled, self::Completed],
            self::PlanCancelled => [self::EntryWindowConfirmed],
            self::Completed, self::Rejected, self::Cancelled => [],
        };
    }

    public function canMoveTo(self $target): bool
    {
        return in_array($target, $this->allowedTargets(), true);
    }

    /**
     * No status can follow this one.
     */
    public function isFinal(): bool
    {
        return $this->allowedTargets() === [];
    }

    /**
     * Whether the move from this status to `$target` must carry a reason: return for revision, reject and cancel
     * (FR-BR-05, FR-BR-08, FR-BR-09), reopen the entry window (FR-EW-14), cancel the plan (FR-PL-05; the Port Admin
     * safety exception too, FR-PL-07).
     */
    public function requiresReason(self $target): bool
    {
        return match ([$this, $target]) {
            [self::Submitted, self::NeedsRevision],
            [self::Submitted, self::Rejected],
            [self::Submitted, self::Cancelled],
            [self::NeedsRevision, self::Cancelled],
            [self::EntryWindowConfirmed, self::CustomsApproved],
            [self::RecommendationGenerated, self::CustomsApproved],
            [self::PlanConfirmed, self::PlanCancelled] => true,
            default => false,
        };
    }
}
