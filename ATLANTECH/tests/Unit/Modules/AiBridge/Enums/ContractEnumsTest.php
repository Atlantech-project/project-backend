<?php

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\BaplieParseSource;
use App\Modules\AiBridge\Enums\ChangedResourceType;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Enums\Part1RunReason;
use App\Modules\AiBridge\Enums\Part2TriggerType;
use App\Modules\AiBridge\Enums\ValidationType;
use App\Modules\Baplie\Enums\BaplieParseRunSource;
use App\Modules\Recommendation\Enums\SolverRunTriggerType;
use App\Modules\Shared\Enums\ResourceKind;

/*
 * P3-I1: AiBridge may use only the shared kernel, so it keeps its own copy of the contract values.
 * These tests fail when a copy drifts from the JSON Schemas or from the domain enum of the same column.
 */

/**
 * @param  class-string<BackedEnum>  $enum
 * @return list<string>
 */
function enumValues(string $enum): array
{
    $values = array_map(fn (BackedEnum $case): string => $case->value, $enum::cases());
    sort($values);

    return $values;
}

/**
 * @return list<string>
 */
function schemaEnum(string $file, string $path): array
{
    $node = json_decode(file_get_contents(__DIR__.'/../../../../../docs/reference/contracts/ai/'.$file), true, flags: JSON_THROW_ON_ERROR);
    foreach (explode('.', $path) as $key) {
        $node = $node[$key];
    }
    sort($node);

    return $node;
}

test('the contract enums match the JSON Schemas', function (string $enum, string $file, string $path) {
    expect(enumValues($enum))->toBe(schemaEnum($file, $path));
})->with([
    'job_type' => [AiJobType::class, 'envelope.schema.json', 'properties.job_type.enum'],
    'C-06 job_type' => [CompletionJobType::class, 'c06-completion.schema.json', 'properties.job_type.enum'],
    'C-01 reason' => [Part1RunReason::class, 'c01-part1-run.schema.json', 'properties.reason.enum'],
    'C-02 trigger_type' => [Part2TriggerType::class, 'c02-part2-solve.schema.json', '$defs.trigger_type.enum'],
    'C-02 changed resource type' => [ChangedResourceType::class, 'c02-part2-solve.schema.json', '$defs.changed_resource.properties.type.enum'],
    'C-04 source' => [BaplieParseSource::class, 'c04-baplie.schema.json', 'properties.source.enum'],
    'C-05 validation_type' => [ValidationType::class, 'c05-validation.schema.json', 'properties.validation_type.enum'],
]);

test('the contract enums match the domain enums of the same columns', function () {
    expect(enumValues(Part2TriggerType::class))->toBe(enumValues(SolverRunTriggerType::class))
        ->and(enumValues(BaplieParseSource::class))->toBe(enumValues(BaplieParseRunSource::class))
        ->and(enumValues(ChangedResourceType::class))->toBe(array_values(array_diff(enumValues(ResourceKind::class), ['EQUIPMENT'])));
});

test('the Part 2 trigger types rank from REPLAN down to NEW_REQUEST', function () {
    $ranked = Part2TriggerType::cases();
    usort($ranked, fn (Part2TriggerType $a, Part2TriggerType $b): int => $b->precedence() <=> $a->precedence());

    expect($ranked)->toBe([Part2TriggerType::Replan, Part2TriggerType::ResourceChange, Part2TriggerType::Manual, Part2TriggerType::NewRequest]);
});
