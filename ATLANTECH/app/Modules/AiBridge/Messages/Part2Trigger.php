<?php

namespace App\Modules\AiBridge\Messages;

use App\Modules\AiBridge\Enums\ChangedResourceType;
use App\Modules\AiBridge\Enums\Part2TriggerType;
use InvalidArgumentException;

/**
 * One trigger the Backend received for a Part 2 solve (CT-10 "Trigger entries").
 * Part2SolveMessage merges a list of them into the entries of one PART2_SOLVE job.
 *
 * It refuses what the C-02 schema would refuse. A solve whose message is refused stays QUEUED, and no other solve can start
 * meanwhile, so a wrong trigger must fail where it is made (P4-K1).
 */
final readonly class Part2Trigger
{
    /**
     * `context_note` in `contracts/ai/c02-part2-solve.schema.json`.
     */
    public const int CONTEXT_NOTE_MAX_LENGTH = 500;

    /**
     * @param  list<int>  $berthingRequestIds
     * @param  list<array{type: ChangedResourceType, id: int}>  $changedResources
     *
     * @throws InvalidArgumentException
     */
    private function __construct(
        public Part2TriggerType $type,
        public array $berthingRequestIds,
        public ?int $requestedByUserId = null,
        public array $changedResources = [],
        public ?int $operationalPlanId = null,
        public ?string $contextNote = null,
    ) {
        if ($berthingRequestIds === [] || count(array_unique($berthingRequestIds)) !== count($berthingRequestIds)) {
            throw new InvalidArgumentException('A Part 2 trigger names at least one berthing request, each once (CT-10).');
        }

        if ($type === Part2TriggerType::ResourceChange && $changedResources === []) {
            throw new InvalidArgumentException('A RESOURCE_CHANGE trigger names at least one changed resource (CT-10).');
        }

        $ids = [...$berthingRequestIds, ...array_column($changedResources, 'id'), $requestedByUserId ?? 1, $operationalPlanId ?? 1];

        if (min($ids) < 1) {
            throw new InvalidArgumentException('The ids of a Part 2 trigger start at 1 (CT-10).');
        }

        if ($contextNote !== null && mb_strlen($contextNote) > self::CONTEXT_NOTE_MAX_LENGTH) {
            throw new InvalidArgumentException('The context note of a Part 2 trigger is too long (CT-10).');
        }
    }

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
