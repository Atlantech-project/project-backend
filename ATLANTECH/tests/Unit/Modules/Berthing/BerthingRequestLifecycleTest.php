<?php

use App\Modules\Berthing\Enums\BerthingRequestStatus as S;

/**
 * P3-G2: the berthing request life cycle is SM-4 exactly (`uml/ATLANTECH_State_Diagrams.md:126-193`, Q3). Every one of the
 * 121 (from, to) pairs is checked against the list below, so an edge added or removed by mistake fails here. The reopen
 * from RECOMMENDATION_GENERATED is FR-EW-14, decided by the lead; the diagram follows (P4-J4 Q1).
 */
const SM4_EDGES = [
    ['SUBMITTED', 'PRELIMINARY_APPROVED', false],
    ['SUBMITTED', 'NEEDS_REVISION', true],
    ['SUBMITTED', 'REJECTED', true],
    ['SUBMITTED', 'CANCELLED', true],
    ['NEEDS_REVISION', 'SUBMITTED', false],
    ['NEEDS_REVISION', 'CANCELLED', true],
    ['PRELIMINARY_APPROVED', 'CUSTOMS_APPROVED', false],
    ['CUSTOMS_APPROVED', 'ENTRY_WINDOW_CONFIRMED', false],
    ['ENTRY_WINDOW_CONFIRMED', 'CUSTOMS_APPROVED', true],
    ['ENTRY_WINDOW_CONFIRMED', 'RECOMMENDATION_GENERATED', false],
    ['RECOMMENDATION_GENERATED', 'PLAN_CONFIRMED', false],
    ['RECOMMENDATION_GENERATED', 'CUSTOMS_APPROVED', true],
    ['PLAN_CONFIRMED', 'PLAN_CANCELLED', true],
    ['PLAN_CONFIRMED', 'COMPLETED', false],
    ['PLAN_CANCELLED', 'ENTRY_WINDOW_CONFIRMED', false],
];

dataset('every status pair', function () {
    foreach (S::cases() as $from) {
        foreach (S::cases() as $to) {
            yield "{$from->value} to {$to->value}" => [$from, $to];
        }
    }
});

/**
 * @return array{bool, bool} Whether SM-4 has the edge, and whether it needs a reason.
 */
function sm4Edge(S $from, S $to): array
{
    foreach (SM4_EDGES as [$edgeFrom, $edgeTo, $needsReason]) {
        if ($edgeFrom === $from->value && $edgeTo === $to->value) {
            return [true, $needsReason];
        }
    }

    return [false, false];
}

it('allows a move only along an SM-4 edge, and asks a reason only where SM-4 and the FRs do', function (S $from, S $to) {
    [$isEdge, $needsReason] = sm4Edge($from, $to);

    expect($from->canMoveTo($to))->toBe($isEdge)
        ->and($from->requiresReason($to))->toBe($needsReason);
})->with('every status pair');

it('has exactly the 15 SM-4 edges', function () {
    $count = array_sum(array_map(fn (S $status): int => count($status->allowedTargets()), S::cases()));

    expect($count)->toBe(15)->and(count(SM4_EDGES))->toBe(15);
});

it('treats COMPLETED, REJECTED and CANCELLED as final, and nothing else', function () {
    $final = array_values(array_filter(S::cases(), fn (S $status): bool => $status->isFinal()));

    expect($final)->toBe([S::Completed, S::Rejected, S::Cancelled]);
});

it('never allows a status to move to itself', function (S $status) {
    expect($status->canMoveTo($status))->toBeFalse();
})->with(S::cases());
