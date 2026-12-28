<?php

namespace App\Modules\Execution\Services;

use App\Modules\Access\Models\User;
use App\Modules\Dispatch\Enums\NotificationLogChannel;
use App\Modules\Dispatch\Enums\NotificationLogRelatedEntityType;
use App\Modules\Dispatch\Enums\NotificationLogStatus;
use App\Modules\Dispatch\Models\NotificationLog;
use App\Modules\Execution\Enums\TaskLabel;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\Execution\Models\TaskLabelRecord;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Support\VersionToken;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The body of `GET /api/v1/sync/changes` (CT-07 section 4): one field user's tasks, notifications and removed tasks.
 * A task is the user's own `plan_components` row (`PlanComponent::visibleTo`), or one taken from them in the last
 * 24 hours. An overridden or cancelled task stays for those 24 hours and is then named once in `removed`.
 */
class MyChanges
{
    private const int LABEL_HOURS = 24;

    private const array RELATIONS = [
        'operationalPlan.planComponents.berth',
        'operationalPlan.planComponents.tugboat',
        'operationalPlan.planComponents.assignedUser',
    ];

    /**
     * @return array{tasks: list<array<string, mixed>>, notifications: list<array<string, mixed>>, removed: list<array{entity: string, id: int}>}
     */
    public function for(User $user, ?CarbonImmutable $since, CarbonImmutable $now): array
    {
        $cutoff = $now->subHours(self::LABEL_HOURS);
        $labels = TaskLabelRecord::query()->where('user_id', $user->id)->get()->keyBy('plan_component_id');

        // Far enough back to name every task whose 24 hours ended since the token.
        $recent = $since === null ? $cutoff : $since->subHours(self::LABEL_HOURS);

        $own = $this->ownComponents($user, $recent, $since !== null);
        $taken = PlanComponent::query()->with(self::RELATIONS)
            ->whereIn('id', $labels->filter(fn (TaskLabelRecord $label): bool => $label->label === TaskLabel::Overridden && $label->set_at->greaterThan($recent))->keys())
            ->where(fn (Builder $other) => $other->whereNull('assigned_user_id')->orWhere('assigned_user_id', '!=', $user->id))
            ->get();

        $components = $own->concat($taken)->sortBy([['planned_start', 'asc'], ['id', 'asc']])->values();
        $statuses = ActualStatusUpdate::query()->whereIn('plan_component_id', $components->pluck('id'))
            ->orderBy('reported_at')->orderBy('id')->get()->keyBy('plan_component_id');
        $vessels = $this->requests($components);

        $tasks = [];
        $removed = [];

        foreach ($components as $component) {
            $label = $labels->get($component->id);
            $plan = $component->operationalPlan;
            $gone = match (true) {
                $plan->status === OperationalPlanStatus::Cancelled => $plan->updated_at,
                $component->assigned_user_id !== $user->id => $label->set_at,
                default => null,
            };

            if ($gone !== null && $gone->lessThanOrEqualTo($cutoff)) {
                if ($since !== null && $gone->greaterThan($recent)) {
                    $removed[] = ['entity' => 'plan_component', 'id' => $component->id];
                }

                continue;
            }

            $status = $statuses->get($component->id);

            if ($since !== null && ! $this->changedSince($since, $component, $status, $label)) {
                continue;
            }

            $systemLabel = match (true) {
                $plan->status === OperationalPlanStatus::Cancelled => TaskLabel::Cancelled,
                $component->assigned_user_id !== $user->id => TaskLabel::Overridden,
                $label?->label === TaskLabel::Updated => TaskLabel::Updated,
                default => null,
            };

            $tasks[] = $this->task($component, $status, $systemLabel, $vessels->get($plan->berthing_request_id));
        }

        return [
            'tasks' => $tasks,
            'notifications' => $this->notifications($user, $since, array_column($tasks, 'id')),
            'removed' => $removed,
        ];
    }

    /**
     * The user's components: of confirmed plans, and of plans cancelled after `$recent`. A completed plan is sent only
     * with a token, as the last update of a task the app already has.
     *
     * @return Collection<int, PlanComponent>
     */
    private function ownComponents(User $user, CarbonImmutable $recent, bool $withCompleted): Collection
    {
        return PlanComponent::query()->with(self::RELATIONS)->visibleTo($user)
            ->where('assigned_user_id', $user->id)
            ->where('component_type', '!=', ComponentType::Berth)
            ->whereHas('operationalPlan', fn (Builder $plan) => $plan
                ->where('status', OperationalPlanStatus::Confirmed)
                ->orWhere(fn (Builder $ended) => $ended
                    ->whereIn('status', $withCompleted ? [OperationalPlanStatus::Cancelled, OperationalPlanStatus::Completed] : [OperationalPlanStatus::Cancelled])
                    ->where('updated_at', '>', $recent)))
            ->get()->toBase();
    }

    private function changedSince(CarbonImmutable $since, PlanComponent $component, ?ActualStatusUpdate $status, ?TaskLabelRecord $label): bool
    {
        $times = $component->operationalPlan->planComponents->pluck('updated_at')
            ->push($component->operationalPlan->updated_at, $status?->received_at, $label?->updated_at)
            ->filter();

        return $times->contains(fn (CarbonInterface $at): bool => $at->greaterThanOrEqualTo($since));
    }

    /**
     * The request of each plan, with its vessel and terminal.
     *
     * @param  Collection<int, PlanComponent>  $components
     * @return Collection<int, object>
     */
    private function requests(Collection $components): Collection
    {
        $ids = $components->map(fn (PlanComponent $component): int => (int) $component->operationalPlan->berthing_request_id)->unique()->values();

        return DB::table('berthing_requests as r')
            ->join('vessels as v', 'v.id', '=', 'r.vessel_id')
            ->leftJoin('terminals as t', 't.id', '=', 'r.requested_terminal_id')
            ->whereIn('r.id', $ids)
            ->get(['r.id', 'v.id as vessel_id', 'v.name as vessel_name', 'v.imo_number', 't.id as terminal_id', 't.name as terminal_name'])
            ->keyBy('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function task(PlanComponent $component, ?ActualStatusUpdate $status, ?TaskLabel $label, object $request): array
    {
        $parts = $component->operationalPlan->planComponents->sortBy('id');
        $berth = $parts->firstWhere('component_type', ComponentType::Berth)?->berth;
        $pilot = $parts->firstWhere('component_type', ComponentType::Pilot)?->assignedUser;

        return [
            'id' => $component->id,
            'version' => VersionToken::of($component),
            'component_type' => $component->component_type->value,
            'status' => $status?->status ?? 'ASSIGNED',
            'planned_start' => VersionToken::format($component->planned_start),
            'planned_end' => VersionToken::format($component->planned_end),
            'plan_status' => $component->operationalPlan->status->value,
            'system_label' => $label?->value,
            'vessel' => ['id' => (int) $request->vessel_id, 'name' => $request->vessel_name, 'imo_number' => $request->imo_number],
            'berth' => $berth === null ? null : ['id' => $berth->id, 'code' => $berth->code],
            'terminal' => $request->terminal_id === null ? null : ['id' => (int) $request->terminal_id, 'name' => $request->terminal_name],
            'tugboats' => $parts->where('component_type', ComponentType::Tug)->pluck('tugboat')->filter()->unique('id')
                ->map(fn ($tug): array => ['id' => $tug->id, 'name' => $tug->name])->values()->all(),
            'pilot' => $pilot === null ? null : ['id' => $pilot->id, 'name' => $pilot->name],
        ];
    }

    /**
     * A push attempt is its own row next to the in-app one, so it is left out.
     *
     * @param  list<int>  $taskIds
     * @return list<array<string, mixed>>
     */
    private function notifications(User $user, ?CarbonImmutable $since, array $taskIds): array
    {
        return NotificationLog::query()->where('user_id', $user->id)->where('channel', '!=', NotificationLogChannel::Push)
            ->where(function (Builder $query) use ($since, $taskIds): void {
                if ($since === null) {
                    $query->where('status', NotificationLogStatus::Sent)
                        ->orWhere(fn (Builder $task) => $task->where('related_entity_type', NotificationLogRelatedEntityType::PlanComponent)->whereIn('related_entity_id', $taskIds));

                    return;
                }

                $query->where('sent_at', '>=', $since)->orWhere('acknowledged_at', '>=', $since);
            })
            ->orderBy('id')->get()
            ->map(fn (NotificationLog $row): array => [
                'id' => $row->id,
                'type' => $row->type->value,
                'related_entity' => ['type' => $row->related_entity_type->value, 'id' => (int) $row->related_entity_id],
                'status' => $row->status->value,
                'sent_at' => VersionToken::format($row->sent_at),
                'acknowledged_at' => $row->acknowledged_at === null ? null : VersionToken::format($row->acknowledged_at),
            ])->all();
    }
}
