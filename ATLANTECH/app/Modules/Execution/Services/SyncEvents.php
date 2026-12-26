<?php

namespace App\Modules\Execution\Services;

use App\Modules\Access\Models\User;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\Dispatch\Enums\NotificationLogChannel;
use App\Modules\Dispatch\Enums\NotificationLogRelatedEntityType;
use App\Modules\Dispatch\Enums\NotificationLogStatus;
use App\Modules\Dispatch\Models\NotificationLog;
use App\Modules\Execution\Enums\SyncEventReason;
use App\Modules\Execution\Enums\SyncEventResult;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\Execution\Models\SyncEventLog;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Applies one event of `POST /api/v1/sync/events` (CT-07 sections 1-3). The effect and the log row are saved in one
 * transaction, so each `client_event_id` acts once. A rejected event is logged too.
 */
class SyncEvents
{
    private const string STATUS_UPDATE = 'STATUS_UPDATE';

    private const string ACKNOWLEDGE = 'ACKNOWLEDGE';

    private const string ROUTE = 'POST /api/v1/sync/events';

    public function __construct(
        private readonly TaskLabels $labels,
        private readonly AuditService $audit,
        private readonly BerthingRequestTransitions $transitions,
    ) {}

    /**
     * @param  array<string, mixed>  $event  Holds a valid `client_event_id`; the rest is unchecked.
     * @return array{client_event_id: string, result: string, reason_code?: string, current?: array{status: string, version: string}}
     */
    public function apply(User $user, array $event): array
    {
        $id = strtolower($event['client_event_id']);

        if ($this->seen($id)) {
            return $this->answer($event, SyncEventResult::Duplicate);
        }

        try {
            return DB::transaction(function () use ($user, $event, $id): array {
                $valid = $this->valid($event);
                [$result, $reason, $current] = match (true) {
                    ! $valid => [SyncEventResult::Rejected, SyncEventReason::InvalidEvent, null],
                    $event['type'] === self::STATUS_UPDATE => $this->statusUpdate($user, $event, $id),
                    default => $this->acknowledge($user, (int) $event['payload']['notification_id']),
                };

                $this->log($user, $event, $id, $result, $reason);

                return [...$this->answer($event, $result, $reason), ...($current === null ? [] : ['current' => $current])];
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A parallel request saved the same event first.
            if ($this->seen($id)) {
                return $this->answer($event, SyncEventResult::Duplicate);
            }

            throw $exception;
        }
    }

    private function seen(string $id): bool
    {
        return SyncEventLog::query()->where('client_event_id', $id)->exists()
            || ActualStatusUpdate::query()->where('client_event_id', $id)->exists();
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function valid(array $event): bool
    {
        $time = ['required', ...ZonedDateTime::rules()];
        $rules = [
            'type' => ['required', Rule::in([self::STATUS_UPDATE, self::ACKNOWLEDGE])],
            'payload' => ['required', 'array'],
            'reported_at' => $time,
            'client_sent_at' => $time,
            'sync_source' => ['required', Rule::in(['MOBILE', 'TABLET'])],
        ];

        $rules += ($event['type'] ?? null) === self::STATUS_UPDATE
            ? ['payload.plan_component_id' => ['required', 'integer', 'min:1'], 'payload.new_status' => ['required', Rule::in(['STARTED', 'DONE'])]]
            : ['payload.notification_id' => ['required', 'integer', 'min:1']];

        return Validator::make($event, $rules)->passes();
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array{SyncEventResult, ?SyncEventReason, ?array{status: string, version: string}}
     */
    private function statusUpdate(User $user, array $event, string $id): array
    {
        $componentId = (int) $event['payload']['plan_component_id'];
        $rejected = fn (SyncEventReason $reason, ?array $current = null): array => [SyncEventResult::Rejected, $reason, $current];

        // Locking reads first: the plan row serialises the updates of one plan, so two last ones cannot both miss
        // the completion.
        $planId = PlanComponent::query()->whereKey($componentId)->lockForUpdate()->value('operational_plan_id');

        if ($planId === null) {
            return $rejected(SyncEventReason::NotFound);
        }

        $plan = OperationalPlan::query()->lockForUpdate()->findOrFail($planId);
        $component = PlanComponent::query()->findOrFail($componentId);

        if ($component->assigned_user_id !== $user->id || ! PlanComponent::query()->visibleTo($user)->whereKey($componentId)->exists()) {
            return $rejected(SyncEventReason::NotAssigned);
        }

        if ($plan->status === OperationalPlanStatus::Cancelled) {
            return $rejected(SyncEventReason::PlanCancelled);
        }

        $current = $this->currentStatus($componentId);
        $next = ['ASSIGNED' => 'STARTED', 'STARTED' => 'DONE'][$current] ?? null;

        if ($event['payload']['new_status'] !== $next) {
            return $rejected(SyncEventReason::IllegalTransition, ['status' => $current, 'version' => VersionToken::of($component)]);
        }

        ActualStatusUpdate::query()->create([
            'client_event_id' => $id,
            'plan_component_id' => $component->id,
            'component_type' => $component->component_type,
            'reported_by' => $user->id,
            'status' => $next,
            'reported_at' => ZonedDateTime::toUtc($event['reported_at']),
            'client_sent_at' => ZonedDateTime::toUtc($event['client_sent_at']),
            'received_at' => now(),
            'clock_skew_suspect' => false,
            'sync_source' => $event['sync_source'],
        ]);
        $this->labels->clearUpdated($component->id, $user->id);

        if ($next === 'DONE') {
            $this->completeWhenDone($user, $plan);
        }

        return [SyncEventResult::Applied, null, null];
    }

    private function currentStatus(int $componentId): string
    {
        $statuses = ActualStatusUpdate::query()->where('plan_component_id', $componentId)->pluck('status');

        return match (true) {
            $statuses->contains('DONE') => 'DONE',
            $statuses->contains('STARTED') => 'STARTED',
            default => 'ASSIGNED',
        };
    }

    /**
     * FR-PL-04: the plan, and with it the request, is completed when all its field tasks are done. Nobody reports the
     * `BERTH` component, so it does not count.
     */
    private function completeWhenDone(User $user, OperationalPlan $plan): void
    {
        $open = PlanComponent::query()->where('operational_plan_id', $plan->id)
            ->where('component_type', '!=', ComponentType::Berth)
            ->whereNotIn('id', ActualStatusUpdate::query()->select('plan_component_id')->where('status', 'DONE'))
            ->exists();

        if ($open || $plan->status !== OperationalPlanStatus::Confirmed) {
            return;
        }

        $plan->update(['status' => OperationalPlanStatus::Completed]);
        $this->audit->record(AuditLogAction::StatusChange, $plan->getTable(), $plan->id, $user->id,
            ['status' => OperationalPlanStatus::Confirmed->value],
            ['status' => OperationalPlanStatus::Completed->value],
        );

        $request = BerthingRequest::query()->lockForUpdate()->findOrFail($plan->berthing_request_id);

        if ($request->status->canMoveTo(BerthingRequestStatus::Completed)) {
            $this->transitions->transition($request, BerthingRequestStatus::Completed, $user, self::ROUTE);
        }
    }

    /**
     * Every `SENT` row of the same user, entity and type is acknowledged (CT-07 section 2). Push rows are never
     * `ACKNOWLEDGED`. Cancelling the re-sends and telling the officer is P5-O3.
     *
     * @return array{SyncEventResult, ?SyncEventReason, null}
     */
    private function acknowledge(User $user, int $notificationId): array
    {
        $notification = NotificationLog::query()->lockForUpdate()->find($notificationId);

        if ($notification === null) {
            return [SyncEventResult::Rejected, SyncEventReason::NotFound, null];
        }

        if ((int) $notification->user_id !== $user->id) {
            return [SyncEventResult::Rejected, SyncEventReason::NotAssigned, null];
        }

        if ($notification->status === NotificationLogStatus::Acknowledged) {
            return [SyncEventResult::Duplicate, null, null];
        }

        NotificationLog::query()
            ->where('user_id', $user->id)
            ->where('related_entity_type', $notification->related_entity_type)
            ->where('related_entity_id', $notification->related_entity_id)
            ->where('type', $notification->type)
            ->where('status', NotificationLogStatus::Sent)
            ->where('channel', '!=', NotificationLogChannel::Push)
            ->update(['status' => NotificationLogStatus::Acknowledged, 'acknowledged_at' => now()]);

        if ($notification->related_entity_type === NotificationLogRelatedEntityType::PlanComponent) {
            $this->labels->clearUpdated((int) $notification->related_entity_id, $user->id);
        }

        return [SyncEventResult::Applied, null, null];
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function log(User $user, array $event, string $id, SyncEventResult $result, ?SyncEventReason $reason): void
    {
        $text = fn (mixed $value, int $length): ?string => is_string($value) ? mb_substr($value, 0, $length) : null;
        $time = fn (mixed $value) => is_string($value) && Validator::make(['at' => $value], ['at' => ZonedDateTime::rules()])->passes()
            ? ZonedDateTime::toUtc($value)
            : null;

        SyncEventLog::query()->create([
            'client_event_id' => $id,
            'user_id' => $user->id,
            'type' => $text($event['type'] ?? null, 40),
            'payload' => is_array($event['payload'] ?? null) ? $event['payload'] : null,
            'result' => $result,
            'reason_code' => $reason,
            'reported_at' => $time($event['reported_at'] ?? null),
            'client_sent_at' => $time($event['client_sent_at'] ?? null),
            'received_at' => now(),
            'sync_source' => $text($event['sync_source'] ?? null, 10),
        ]);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array{client_event_id: string, result: string, reason_code?: string}
     */
    private function answer(array $event, SyncEventResult $result, ?SyncEventReason $reason = null): array
    {
        return [
            'client_event_id' => $event['client_event_id'],
            'result' => $result->value,
            ...($reason === null ? [] : ['reason_code' => $reason->value]),
        ];
    }
}
