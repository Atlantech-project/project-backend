<?php

namespace App\Modules\Execution\Services;

use App\Modules\Access\Models\User;
use App\Modules\Dispatch\Enums\NotificationLogChannel;
use App\Modules\Dispatch\Enums\NotificationLogRelatedEntityType;
use App\Modules\Dispatch\Enums\NotificationLogStatus;
use App\Modules\Dispatch\Models\NotificationLog;
use App\Modules\Execution\Enums\SyncEventReason;
use App\Modules\Execution\Enums\SyncEventResult;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\Execution\Models\SyncEventLog;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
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

    public function __construct(private readonly TaskLabels $labels) {}

    /**
     * @param  array<string, mixed>  $event  Holds a valid `client_event_id`; the rest is unchecked.
     * @return array{client_event_id: string, result: string, reason_code?: string}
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
                [$result, $reason] = match (true) {
                    ! $valid => [SyncEventResult::Rejected, SyncEventReason::InvalidEvent],
                    $event['type'] === self::STATUS_UPDATE => $this->statusUpdate($user, $event, $id),
                    default => $this->acknowledge($user, (int) $event['payload']['notification_id']),
                };

                $this->log($user, $event, $id, $result, $reason);

                return $this->answer($event, $result, $reason);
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
     * @return array{SyncEventResult, ?SyncEventReason}
     */
    private function statusUpdate(User $user, array $event, string $id): array
    {
        $componentId = (int) $event['payload']['plan_component_id'];
        $component = PlanComponent::query()->with('operationalPlan')->lockForUpdate()->find($componentId);

        if ($component === null) {
            return [SyncEventResult::Rejected, SyncEventReason::NotFound];
        }

        if ($component->assigned_user_id !== $user->id || ! PlanComponent::query()->visibleTo($user)->whereKey($componentId)->exists()) {
            return [SyncEventResult::Rejected, SyncEventReason::NotAssigned];
        }

        if ($component->operationalPlan->status === OperationalPlanStatus::Cancelled) {
            return [SyncEventResult::Rejected, SyncEventReason::PlanCancelled];
        }

        ActualStatusUpdate::query()->create([
            'client_event_id' => $id,
            'plan_component_id' => $component->id,
            'component_type' => $component->component_type,
            'reported_by' => $user->id,
            'status' => $event['payload']['new_status'],
            'reported_at' => ZonedDateTime::toUtc($event['reported_at']),
            'client_sent_at' => ZonedDateTime::toUtc($event['client_sent_at']),
            'received_at' => now(),
            'clock_skew_suspect' => false,
            'sync_source' => $event['sync_source'],
        ]);
        $this->labels->clearUpdated($component->id, $user->id);

        return [SyncEventResult::Applied, null];
    }

    /**
     * Every `SENT` row of the same user, entity and type is acknowledged (CT-07 section 2). Push rows are never
     * `ACKNOWLEDGED`. Cancelling the re-sends and telling the officer is P5-O3.
     *
     * @return array{SyncEventResult, ?SyncEventReason}
     */
    private function acknowledge(User $user, int $notificationId): array
    {
        $notification = NotificationLog::query()->lockForUpdate()->find($notificationId);

        if ($notification === null) {
            return [SyncEventResult::Rejected, SyncEventReason::NotFound];
        }

        if ((int) $notification->user_id !== $user->id) {
            return [SyncEventResult::Rejected, SyncEventReason::NotAssigned];
        }

        if ($notification->status === NotificationLogStatus::Acknowledged) {
            return [SyncEventResult::Duplicate, null];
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

        return [SyncEventResult::Applied, null];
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
