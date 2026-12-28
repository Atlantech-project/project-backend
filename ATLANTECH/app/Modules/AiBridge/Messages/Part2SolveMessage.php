<?php

namespace App\Modules\AiBridge\Messages;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\Part2TriggerType;
use InvalidArgumentException;

/**
 * C-02 · PART2_SOLVE on `queue:part2` (CT-10). `run_id` is `solver_runs.id`.
 * Applies the sending rules the schema cannot express: one entry per request, the highest-precedence
 * trigger wins, NEW_REQUEST and RESOURCE_CHANGE entries merge, and the envelope user is the last MANUAL user.
 */
final class Part2SolveMessage
{
    /**
     * @param  list<Part2Trigger>  $triggers  In the order the Backend received them.
     */
    public static function make(int $solverRunId, array $triggers): AiJob
    {
        if ($triggers === []) {
            throw new InvalidArgumentException('A Part 2 solve needs at least one trigger (CT-10: no empty solves).');
        }

        $winnerByRequest = self::winningTriggerPerRequest($triggers);
        $entries = [];
        $triggeredByUserId = null;

        foreach ($triggers as $index => $trigger) {
            $requestIds = array_keys($winnerByRequest, $index, true);
            if ($requestIds === [] && ! self::mergesIntoResourceChange($trigger, $winnerByRequest, $triggers)) {
                continue;
            }

            $mergesWithSameType = in_array($trigger->type, [Part2TriggerType::NewRequest, Part2TriggerType::ResourceChange], true);
            $key = $mergesWithSameType ? $trigger->type->value : "{$trigger->type->value}#{$index}";

            $entry = $entries[$key] ?? ['trigger_type' => $trigger->type->value, 'berthing_request_ids' => []];
            $entry['berthing_request_ids'] = [...$entry['berthing_request_ids'], ...$requestIds];

            if ($trigger->type === Part2TriggerType::Manual) {
                $entry['requested_by_user_id'] = $trigger->requestedByUserId;
                if ($trigger->contextNote !== null) {
                    $entry['context_note'] = $trigger->contextNote;
                }
                $triggeredByUserId = $trigger->requestedByUserId;
            }

            if ($trigger->type === Part2TriggerType::ResourceChange) {
                foreach ($trigger->changedResources as $resource) {
                    $entry['changed_resources']["{$resource['type']->value}:{$resource['id']}"] = [
                        'type' => $resource['type']->value,
                        'id' => $resource['id'],
                    ];
                }
            }

            if ($trigger->type === Part2TriggerType::Replan) {
                $entry['operational_plan_id'] = $trigger->operationalPlanId;
            }

            $entries[$key] = $entry;
        }

        $entries = array_map(function (array $entry): array {
            if (isset($entry['changed_resources'])) {
                $entry['changed_resources'] = array_values($entry['changed_resources']);
            }

            return $entry;
        }, array_values($entries));

        usort($entries, fn (array $a, array $b): int => Part2TriggerType::from($b['trigger_type'])->precedence()
            <=> Part2TriggerType::from($a['trigger_type'])->precedence());

        return new AiJob(AiJobType::Part2Solve, $solverRunId, $triggeredByUserId, [
            'trigger_type' => $entries[0]['trigger_type'],
            'triggers' => $entries,
        ]);
    }

    /**
     * For each request id, the index of the trigger that keeps it: the highest precedence, and the last received on a tie.
     *
     * @param  list<Part2Trigger>  $triggers
     * @return array<int, int>
     */
    private static function winningTriggerPerRequest(array $triggers): array
    {
        $winnerByRequest = [];

        foreach ($triggers as $index => $trigger) {
            foreach ($trigger->berthingRequestIds as $requestId) {
                $current = $winnerByRequest[$requestId] ?? null;
                if ($current === null || $trigger->type->precedence() >= $triggers[$current]->type->precedence()) {
                    $winnerByRequest[$requestId] = $index;
                }
            }
        }

        return $winnerByRequest;
    }

    /**
     * Whether a RESOURCE_CHANGE trigger that keeps no request itself still brings its `changed_resources`: another
     * RESOURCE_CHANGE keeps one of its requests, and the two merge (CT-10).
     *
     * @param  array<int, int>  $winnerByRequest
     * @param  list<Part2Trigger>  $triggers
     */
    private static function mergesIntoResourceChange(Part2Trigger $trigger, array $winnerByRequest, array $triggers): bool
    {
        return $trigger->type === Part2TriggerType::ResourceChange && array_any(
            $trigger->berthingRequestIds,
            fn (int $requestId): bool => $triggers[$winnerByRequest[$requestId]]->type === Part2TriggerType::ResourceChange,
        );
    }
}
