<?php

namespace App\Modules\Recommendation\Models;

use App\Modules\AiBridge\Enums\ChangedResourceType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\Recommendation\Enums\SolverRunTriggerType;
use Database\Factories\Recommendation\Part2HeldTriggerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The `part2_held_triggers` table: a Part 2 trigger received and not sent yet (CT-10 "One solve at a time", P4-K1). Deleted
 * when a solve takes it; what was sent stays in `ai_job_dispatches`. Backend only.
 */
#[Table(name: 'part2_held_triggers', timestamps: false)]
#[Fillable(['trigger_type', 'berthing_request_ids', 'requested_by_user_id', 'changed_resources', 'operational_plan_id', 'context_note'])]
#[UseFactory(Part2HeldTriggerFactory::class)]
class Part2HeldTrigger extends Model
{
    /** @use HasFactory<Part2HeldTriggerFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trigger_type' => SolverRunTriggerType::class,
            'berthing_request_ids' => 'array',
            'changed_resources' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public static function fromTrigger(Part2Trigger $trigger): self
    {
        return new self([
            'trigger_type' => SolverRunTriggerType::from($trigger->type->value),
            'berthing_request_ids' => $trigger->berthingRequestIds,
            'requested_by_user_id' => $trigger->requestedByUserId,
            'changed_resources' => $trigger->changedResources === [] ? null : $trigger->changedResources,
            'operational_plan_id' => $trigger->operationalPlanId,
            'context_note' => $trigger->contextNote,
        ]);
    }

    /**
     * The trigger as it was received, for the requests that may still be sent.
     *
     * @param  non-empty-list<int>  $berthingRequestIds
     */
    public function toTrigger(array $berthingRequestIds): Part2Trigger
    {
        return match ($this->trigger_type) {
            SolverRunTriggerType::NewRequest => Part2Trigger::newRequest($berthingRequestIds),
            SolverRunTriggerType::Manual => Part2Trigger::manual($berthingRequestIds, $this->requested_by_user_id, $this->context_note),
            SolverRunTriggerType::ResourceChange => Part2Trigger::resourceChange($berthingRequestIds, array_map(
                fn (array $resource): array => ['type' => ChangedResourceType::from($resource['type']), 'id' => $resource['id']],
                $this->changed_resources,
            )),
            SolverRunTriggerType::Replan => Part2Trigger::replan($berthingRequestIds[0], $this->operational_plan_id),
        };
    }
}
