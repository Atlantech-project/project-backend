<?php

namespace App\Modules\Plan\Services;

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\User;
use App\Modules\MasterData\Enums\FacilityStatus;
use App\Modules\MasterData\Enums\TugboatStatus;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\PilotSchedule;
use App\Modules\MasterData\Models\Tugboat;
use App\Modules\MasterData\Models\TugMasterProfile;
use App\Modules\MasterData\Models\TugMasterSchedule;
use App\Modules\MasterData\Services\PortClock;
use App\Modules\MasterData\Services\ShiftInterval;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Enums\PlanComponentReservationState;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Recommendation\Models\RecommendationOptionTug;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Enums\ResourceKind;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether a berth, a tug or a pilot is free for a job: the one definition of "available" that DEC-32 asks for. The
 * confirmation uses it here, and the assignment of people uses it later (P5-M1, P5-M2).
 *
 * It takes no locks. A caller that books the resource locks its row first, and reads nothing before that lock: a plain read
 * would fix the snapshot (REPEATABLE READ) and hide a booking that was committed while the caller waited.
 *
 * Intervals are half-open, so back-to-back jobs do not overlap.
 */
class ResourceAvailability
{
    /**
     * Only option 1 of a version in one of these states holds its tugs and pilot (DEC-32 rule 3b).
     */
    private const array HOLDING_STATUSES = [RecommendationStatus::PendingReview, RecommendationStatus::ModifiedByStaff];

    /**
     * Every resource of an option that is not available for its job. Option 1 already holds its tugs and pilot, so only
     * confirmed plans can refuse it; options 2 and 3 hold nothing and also give way to option 1 of the other requests
     * (DEC-32 rule 6).
     *
     * @param  int  $berthingRequestId  The request of the option: what it holds itself does not count.
     * @return list<array{type: ResourceKind, id: int}>
     */
    public function unavailableIn(RecommendationOption $option, int $berthingRequestId): array
    {
        $givesWayToProposals = $option->option_rank !== 1;
        $unavailable = [];

        if (! $this->berthIsAvailable($option->berth_id, $option->planned_start, $option->planned_end, $berthingRequestId)) {
            $unavailable[] = ['type' => ResourceKind::Berth, 'id' => $option->berth_id];
        }

        foreach ($option->recommendationOptionTugsByOption->sortBy('tugboat_id') as $tug) {
            [$start, $end] = self::tugJob($option, $tug);

            if (! $this->tugIsAvailable($tug->tugboat_id, $start, $end, $berthingRequestId, $givesWayToProposals)) {
                $unavailable[] = ['type' => ResourceKind::Tug, 'id' => $tug->tugboat_id];
            }
        }

        if ($option->pilot_user_id !== null) {
            [$start, $end] = self::pilotJob($option);

            if (! $this->pilotIsAvailable($option->pilot_user_id, $start, $end, $berthingRequestId, $givesWayToProposals)) {
                $unavailable[] = ['type' => ResourceKind::Pilot, 'id' => $option->pilot_user_id];
            }
        }

        return $unavailable;
    }

    /**
     * The job of one tug, or the whole berth stay when the solver gave none (DEC-32 rule 4).
     *
     * @return array{CarbonInterface, CarbonInterface}
     */
    public static function tugJob(RecommendationOption $option, RecommendationOptionTug $tug): array
    {
        return [$tug->planned_start ?? $option->planned_start, $tug->planned_end ?? $option->planned_end];
    }

    /**
     * The pilotage job, or the whole berth stay when the solver gave none (DEC-32 rule 4).
     *
     * @return array{CarbonInterface, CarbonInterface}
     */
    public static function pilotJob(RecommendationOption $option): array
    {
        return [$option->pilot_start ?? $option->planned_start, $option->pilot_end ?? $option->planned_end];
    }

    /**
     * A berth is held by confirmed plans only: DEC-32 rule 3b names pilots and tugs, not berths (P4-L1 Q6).
     */
    public function berthIsAvailable(int $berthId, CarbonInterface $start, CarbonInterface $end, ?int $exceptRequestId = null): bool
    {
        return Berth::query()->whereKey($berthId)->where('status', FacilityStatus::Active)->exists()
            && $this->reserved(ComponentType::Berth, $start, $end, $exceptRequestId)->where('plan_components.berth_id', $berthId)->doesntExist();
    }

    /**
     * DEC-32 rule 1.
     *
     * @param  bool  $countProposals  Whether option 1 of a pending recommendation makes the pilot busy.
     */
    public function pilotIsAvailable(int $userId, CarbonInterface $start, CarbonInterface $end, ?int $exceptRequestId = null, bool $countProposals = true): bool
    {
        return $this->holdsRole($userId, Role::MarinePilot)
            && $this->isOnShift(PilotSchedule::query()->where('pilot_user_id', $userId), $start, $end)
            && ! $this->pilotIsBusy($userId, $start, $end, $exceptRequestId, $countProposals);
    }

    /**
     * DEC-32 rule 2. `BUSY` is what the tug does now, so it says nothing about the time of the job.
     *
     * @param  bool  $countProposals  Whether option 1 of a pending recommendation makes the tug busy.
     */
    public function tugIsAvailable(int $tugboatId, CarbonInterface $start, CarbonInterface $end, ?int $exceptRequestId = null, bool $countProposals = true): bool
    {
        $isInService = Tugboat::query()->whereKey($tugboatId)
            ->whereNotIn('status', [TugboatStatus::Maintenance, TugboatStatus::Inactive])
            ->exists();
        $masterId = TugMasterProfile::query()->where('assigned_tugboat_id', $tugboatId)->value('user_id');

        return $isInService
            && $masterId !== null
            && $this->holdsRole($masterId, Role::TugMaster)
            && $this->isOnShift(TugMasterSchedule::query()->where('tug_master_user_id', $masterId), $start, $end)
            && ! $this->tugIsBusy($tugboatId, $masterId, $start, $end, $exceptRequestId, $countProposals);
    }

    private function holdsRole(int $userId, Role $role): bool
    {
        return User::query()->whereKey($userId)->where('is_active', true)
            ->whereHas('activeRoleAssignment', fn (Builder $assignment) => $assignment->where('role', $role))
            ->exists();
    }

    /**
     * One shift covers the whole job; a job that crosses a shift change does not count (DEC-32 rule 1b).
     *
     * @param  Builder<PilotSchedule>|Builder<TugMasterSchedule>  $schedules  Of one person.
     */
    private function isOnShift(Builder $schedules, CarbonInterface $start, CarbonInterface $end): bool
    {
        $timezone = PortClock::timezone();
        $localDay = CarbonImmutable::instance($start)->setTimezone($timezone);

        // A night shift that covers the start may have begun on the day before.
        return $schedules->with('portShift')
            ->whereBetween('shift_date', [$localDay->subDay()->toDateString(), $localDay->toDateString()])
            ->get()
            ->contains(fn (PilotSchedule|TugMasterSchedule $entry): bool => ShiftInterval::of($entry->shift_date->toDateString(), $entry->portShift, $timezone)->covers($start, $end));
    }

    /**
     * Until an officer assigns someone, the pilot of a confirmed plan is the one of its option (DEC-32 rule 4).
     */
    private function pilotIsBusy(int $userId, CarbonInterface $start, CarbonInterface $end, ?int $exceptRequestId, bool $countProposals): bool
    {
        $isReserved = $this->reserved(ComponentType::Pilot, $start, $end, $exceptRequestId)
            ->join('recommendation_options as chosen', 'chosen.id', '=', 'plan.recommendation_option_id')
            ->whereRaw('COALESCE(plan_components.assigned_user_id, chosen.pilot_user_id) = ?', [$userId])
            ->exists();

        return $isReserved || ($countProposals && $this->proposed($exceptRequestId)
            ->where('recommendation_options.pilot_user_id', $userId)
            ->whereRaw('COALESCE(recommendation_options.pilot_start, recommendation_options.planned_start) < ?', [$end])
            ->whereRaw('COALESCE(recommendation_options.pilot_end, recommendation_options.planned_end) > ?', [$start])
            ->exists());
    }

    /**
     * The tug is busy when it is booked, or when its tug master was assigned to an overlapping job of another tug.
     */
    private function tugIsBusy(int $tugboatId, int $masterId, CarbonInterface $start, CarbonInterface $end, ?int $exceptRequestId, bool $countProposals): bool
    {
        $isReserved = $this->reserved(ComponentType::Tug, $start, $end, $exceptRequestId)
            ->where(fn (Builder $component) => $component
                ->where('plan_components.tugboat_id', $tugboatId)
                ->orWhere('plan_components.assigned_user_id', $masterId))
            ->exists();

        return $isReserved || ($countProposals && $this->proposed($exceptRequestId)
            ->join('recommendation_option_tugs as tug', 'tug.option_id', '=', 'recommendation_options.id')
            ->where('tug.tugboat_id', $tugboatId)
            ->whereRaw('COALESCE(tug.planned_start, recommendation_options.planned_start) < ?', [$end])
            ->whereRaw('COALESCE(tug.planned_end, recommendation_options.planned_end) > ?', [$start])
            ->exists());
    }

    /**
     * What confirmed plans hold over an interval (AIBD-017). A component that a cancellation or a re-plan released is free.
     *
     * @return Builder<PlanComponent>
     */
    private function reserved(ComponentType $type, CarbonInterface $start, CarbonInterface $end, ?int $exceptRequestId): Builder
    {
        return PlanComponent::query()
            ->join('operational_plans as plan', 'plan.id', '=', 'plan_components.operational_plan_id')
            ->where('plan.status', OperationalPlanStatus::Confirmed)
            ->where('plan_components.component_type', $type)
            ->where('plan_components.reservation_state', PlanComponentReservationState::Reserved)
            ->where('plan_components.planned_start', '<', $end)
            ->where('plan_components.planned_end', '>', $start)
            ->when($exceptRequestId !== null, fn (Builder $component) => $component->where('plan.berthing_request_id', '!=', $exceptRequestId));
    }

    /**
     * Option 1 of the pending recommendations.
     *
     * @return Builder<RecommendationOption>
     */
    private function proposed(?int $exceptRequestId): Builder
    {
        return RecommendationOption::query()
            ->join('recommendations as version', 'version.id', '=', 'recommendation_options.recommendation_id')
            ->whereIn('version.status', self::HOLDING_STATUSES)
            ->where('recommendation_options.option_rank', 1)
            ->when($exceptRequestId !== null, fn (Builder $option) => $option->where('version.berthing_request_id', '!=', $exceptRequestId));
    }
}
