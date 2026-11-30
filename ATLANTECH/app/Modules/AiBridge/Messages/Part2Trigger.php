<?php

namespace App\Modules\AiBridge\Messages;

use App\Modules\AiBridge\Enums\ChangedResourceType;
use App\Modules\AiBridge\Enums\Part2TriggerType;

/**
 * One trigger the Backend received for a Part 2 solve (CT-10 "Trigger entries").
 * Part2SolveMessage merges a list of them into the entries of one PART2_SOLVE job.
 */
final readonly class Part2Trigger
{
    /**
     * @param  list<int>  $berthingRequestIds
     * @param  list<array{type: ChangedResourceType, id: int}>  $changedResources
     */
    private function __construct(
        public Part2TriggerType $type,
        public array $berthingRequestIds,
        public ?int $requestedByUserId = null,
        public array $changedResources = [],
        public ?int $operationalPlanId = null,
        public ?string $contextNote = null,
    ) {}

    /**
     * @param  list<int>  $berthingRequestIds
     */
    public static function newRequest(array $berthingRequestIds): self
    {
        return new self(Part2TriggerType::NewRequest, $berthingRequestIds);
    }

    /**
     * @param  list<int>  $berthingRequestIds
     */
    public static function manual(array $berthingRequestIds, int $requestedByUserId, ?string $contextNote = null): self
    {
        return new self(Part2TriggerType::Manual, $berthingRequestIds, requestedByUserId: $requestedByUserId, contextNote: $contextNote);
    }

    /**
     * @param  list<int>  $berthingRequestIds
     * @param  list<array{type: ChangedResourceType, id: int}>  $changedResources
     */
    public static function resourceChange(array $berthingRequestIds, array $changedResources): self
    {
        return new self(Part2TriggerType::ResourceChange, $berthingRequestIds, changedResources: $changedResources);
    }

    public static function replan(int $berthingRequestId, int $operationalPlanId): self
    {
        return new self(Part2TriggerType::Replan, [$berthingRequestId], operationalPlanId: $operationalPlanId);
    }
}
