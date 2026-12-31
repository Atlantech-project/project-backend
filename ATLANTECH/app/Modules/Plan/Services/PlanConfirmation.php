<?php

namespace App\Modules\Plan\Services;

use App\Modules\Access\Models\User;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\PilotProfile;
use App\Modules\MasterData\Models\Tugboat;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Enums\PlanComponentReservationState;
use App\Modules\Plan\Events\OperationalPlanConfirmed;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Recommendation\Enums\RecommendationPurpose;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Recommendation\Models\RecommendationReview;
use App\Modules\Recommendation\Services\RequestRecommendations;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Enums\TerminalType;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Confirm one option of the reviewed, current recommendation (P4-L1, FR-PL-01 to FR-PL-03, SM-5, AIBD-017): lock the berth,
 * the tugs and the pilot, check that they are still free, and book them with the plan. Two confirmations can never book the
 * same resource, because the second one waits for the lock and then sees the booking of the first.
 */
class PlanConfirmation
{
    /**
     * A solve for this request can deadlock with the confirmation: the worker's inserts take a shared lock on the tug and
     * pilot rows (foreign keys), and no lock order avoids it (measured, P4-L1 section 3). MySQL rolls the confirmation back,
     * and the next attempt sees what the worker wrote.
     */
    private const int DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private readonly AuditService $audit,
        private readonly BerthingRequestTransitions $transitions,
        private readonly RequestRecommendations $recommendations,
        private readonly ResourceAvailability $availability,
    ) {}

    /**
     * One transaction: the locks, the checks, then the plan, its components, the version and the request with their audit
     * rows. A refusal is audited after the rollback.
     *
     * @param  string  $version  Of the recommendation the user is looking at, not of the request.
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ApiProblemException 409 VERSION_CONFLICT, CONFLICT or RESOURCE_UNAVAILABLE.
     * @throws ValidationException 422 when the option is not one of the current version.
     */
    public function confirm(BerthingRequest $request, string $version, int $optionId, User $actor, string $route): OperationalPlan
    {
        // Read before the transaction, to know which rows to lock. Workers insert options and nobody changes them (CT-15).
        $option = RecommendationOption::query()
            ->with('recommendationOptionTugsByOption')
            ->whereHas('recommendation', fn ($recommendation) => $recommendation->where('berthing_request_id', $request->id))
            ->find($optionId);

        try {
            return DB::transaction(function () use ($request, $version, $option, $actor, $route): OperationalPlan {
                $locked = $this->lock($request, $option);

                // The version before the business rules (FR-GL-01).
                $recommendation = $this->currentVersion($locked, $version);
                $this->assertAwaitsConfirmation($locked);
                $this->assertConfirmable($recommendation);
                $this->assertReviewed($recommendation, $actor);
                $option = $this->confirmableOption($option, $recommendation);
                $this->assertResourcesAvailable($option, $locked);

                return $this->book($locked, $recommendation, $option, $actor, $route);
            }, self::DEADLOCK_ATTEMPTS);
        } catch (ApiProblemException $refusal) {
            $this->audit->rejectedAttempt($route, $refusal->errorCode, $this->auditReason($refusal), $actor->id, $actor->username, $request->getTable(), $request->id);

            throw $refusal;
        }
    }

    /**
     * Every lock comes before the first plain read, which would fix the snapshot (REPEATABLE READ) and hide a booking that
     * another confirmation commits while this one waits. The order is the same for every confirmation: the request, the
     * version, the berth, the tugs by id, the pilot.
     */
    private function lock(BerthingRequest $request, ?RecommendationOption $option): BerthingRequest
    {
        $locked = BerthingRequest::query()->lockForUpdate()->findOrFail($request->id);

        if ($option === null) {
            return $locked;
        }

        Recommendation::query()->lockForUpdate()->find($option->recommendation_id);
        Berth::query()->lockForUpdate()->find($option->berth_id);
        Tugboat::query()->whereKey($option->recommendationOptionTugsByOption->pluck('tugboat_id'))->orderBy('id')->lockForUpdate()->get();

        if ($option->pilot_user_id !== null) {
            PilotProfile::query()->lockForUpdate()->find($option->pilot_user_id);
        }

        return $locked;
    }

    private function assertAwaitsConfirmation(BerthingRequest $request): void
    {
        if ($request->status === BerthingRequestStatus::PlanConfirmed) {
            throw ApiProblemException::conflict('errors.recommendations.plan_confirmed');
        }

        if ($request->status !== BerthingRequestStatus::RecommendationGenerated) {
            throw ApiProblemException::conflict('errors.berthing_requests.illegal_transition');
        }
    }

    /**
     * The version the GET shows as current (the shared rule of P4-K2) must be the one the user is looking at.
     */
    private function currentVersion(BerthingRequest $request, string $version): Recommendation
    {
        $current = $this->recommendations->current($this->recommendations->versions($request))
            ?? throw ApiProblemException::versionConflict(['id' => null, 'version' => null]);

        VersionToken::assertCurrent($current, $version);

        return $current;
    }

    /**
     * The shared rule falls back to the newest version when none can be acted on, so its state is checked too. A
     * `DELAY_REPLAN` proposal has its own confirmation (FR-PL-09).
     */
    private function assertConfirmable(Recommendation $recommendation): void
    {
        if ($recommendation->purpose !== RecommendationPurpose::Initial
            || ! in_array($recommendation->status, [RecommendationStatus::PendingReview, RecommendationStatus::ModifiedByStaff], true)) {
            throw ApiProblemException::conflict('errors.recommendations.not_confirmable');
        }
    }

    /**
     * Reading the recommendation records the review (P4-K2, FR-RC-12). The user who confirms must be one who read it.
     */
    private function assertReviewed(Recommendation $recommendation, User $actor): void
    {
        if (RecommendationReview::query()->where('recommendation_id', $recommendation->id)->where('user_id', $actor->id)->doesntExist()) {
            throw ApiProblemException::conflict('errors.recommendations.not_reviewed');
        }
    }

    private function confirmableOption(?RecommendationOption $option, Recommendation $recommendation): RecommendationOption
    {
        if ($option?->recommendation_id !== $recommendation->id) {
            throw ValidationException::withMessages(['recommendation_option_id' => 'errors.recommendations.option_not_in_version']);
        }

        if ($option->pilot_user_id === null) {
            throw ApiProblemException::conflict('errors.recommendations.option_incomplete');
        }

        if ($option->planned_start->isPast()) {
            throw ApiProblemException::conflict('errors.recommendations.option_expired');
        }

        return $option;
    }

    private function assertResourcesAvailable(RecommendationOption $option, BerthingRequest $request): void
    {
        $unavailable = $this->availability->unavailableIn($option, $request->id);

        if ($unavailable !== []) {
            throw ApiProblemException::resourceUnavailable($unavailable);
        }
    }

    private function book(BerthingRequest $request, Recommendation $recommendation, RecommendationOption $option, User $actor, string $route): OperationalPlan
    {
        $plan = null;

        $this->transitions->transition(
            $request,
            BerthingRequestStatus::PlanConfirmed,
            $actor,
            $route,
            alsoInTransaction: function (BerthingRequest $confirmed) use ($recommendation, $option, $actor, &$plan): void {
                $plan = $this->createPlan($confirmed, $recommendation, $option, $actor);
                $this->confirmVersion($recommendation, $actor);

                OperationalPlanConfirmed::dispatch($plan->id, $confirmed->id, $actor->id);
            },
        );

        return $plan;
    }

    private function createPlan(BerthingRequest $request, Recommendation $recommendation, RecommendationOption $option, User $actor): OperationalPlan
    {
        $plan = OperationalPlan::query()->create([
            'berthing_request_id' => $request->id,
            'recommendation_id' => $recommendation->id,
            'recommendation_option_id' => $option->id,
            'status' => OperationalPlanStatus::Confirmed,
            'confirmed_by' => $actor->id,
            'confirmed_at' => now(),
        ])->refresh();
        $this->audit->recordCreated($plan, $actor->id);

        foreach ($this->components($request, $option) as $component) {
            $created = $plan->planComponents()->create([...$component, 'reservation_state' => PlanComponentReservationState::Reserved]);
            $this->audit->recordCreated($created->refresh(), $actor->id);
        }

        return $plan->load('planComponents');
    }

    /**
     * FR-PL-03, SM-5. Nobody is assigned yet, so every part starts as UNASSIGNED. The PILOT part names no pilot: until an
     * officer assigns one, the pilot is the one of the plan's option (DEC-32 rule 4).
     *
     * @return list<array<string, mixed>>
     */
    private function components(BerthingRequest $request, RecommendationOption $option): array
    {
        $berthStay = ['planned_start' => $option->planned_start, 'planned_end' => $option->planned_end];
        [$pilotStart, $pilotEnd] = ResourceAvailability::pilotJob($option);

        $components = [
            ['component_type' => ComponentType::Berth, 'berth_id' => $option->berth_id, ...$berthStay],
            ['component_type' => ComponentType::Pilot, 'planned_start' => $pilotStart, 'planned_end' => $pilotEnd],
        ];

        foreach ($option->recommendationOptionTugsByOption->sortBy('tugboat_id') as $tug) {
            [$tugStart, $tugEnd] = ResourceAvailability::tugJob($option, $tug);
            $components[] = ['component_type' => ComponentType::Tug, 'tugboat_id' => $tug->tugboat_id, 'planned_start' => $tugStart, 'planned_end' => $tugEnd];
        }

        if ($this->hasYardPart($request)) {
            $components[] = ['component_type' => ComponentType::TerminalOps, 'terminal_id' => $request->requested_terminal_id, ...$berthStay];
        }

        return $components;
    }

    /**
     * Only a container ship at a container terminal has yard work, the rule the departure uses too (P5-O4).
     */
    private function hasYardPart(BerthingRequest $request): bool
    {
        return $request->vessel->vesselType->code === VesselType::CONTAINER
            && $request->requestedTerminal->terminal_type === TerminalType::Container;
    }

    private function confirmVersion(Recommendation $recommendation, User $actor): void
    {
        $from = $recommendation->status;
        $recommendation->forceFill(['status' => RecommendationStatus::Confirmed])->save();

        $this->audit->record(AuditLogAction::StatusChange, $recommendation->getTable(), $recommendation->id, $actor->id,
            ['status' => $from->value],
            ['status' => RecommendationStatus::Confirmed->value],
        );
    }

    private function auditReason(ApiProblemException $refusal): string
    {
        return match ($refusal->errorCode) {
            ErrorCode::VersionConflict => 'stale_version',
            ErrorCode::ResourceUnavailable => 'resource_unavailable',
            default => Str::afterLast((string) $refusal->messageKey, '.'),
        };
    }
}
