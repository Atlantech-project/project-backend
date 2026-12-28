<?php

use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\CompletionSource;
use App\Modules\AiBridge\Completion\RunOutcome;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Enums\RunJobType;

/*
 * P4-K1 (Q5): how a Part 2 solve ended (CT-10, CT-14), the same whether the C-06 message or the poller brings it.
 */

/**
 * @param  array<string, mixed>|null  $detail  `solver_runs.result_detail`
 * @param  array<string, mixed>|null  $message  The C-06 body, or null for the poller.
 */
function solveOutcome(string $status, ?array $detail, ?array $message = null): RunOutcome
{
    $completion = $message === null
        ? CompletionMessage::forRun(RunJobType::Part2Solve, 2302)
        : new CompletionMessage(CompletionJobType::Part2Solve, 2302, 'b81e0c2d-4f5a-4b6c-8d7e-9f0a1b2c3d4e', CompletionSource::Message, $message);

    return RunOutcome::of(RunJobType::Part2Solve, (object) [
        'status' => $status,
        'result_detail' => $detail === null ? null : json_encode($detail),
    ], $completion);
}

it('does not call a FIFO fallback failed, although its run status is ERROR', function (?array $message) {
    $outcome = solveOutcome('ERROR', [
        'outcome' => 'FIFO_FALLBACK', 'failure_reason' => ['error_category' => 'TIMEOUT', 'message' => 'limit'], 'requests' => [],
    ], $message);

    expect($outcome->failed())->toBeFalse()
        ->and($outcome->outcome)->toBe('FIFO_FALLBACK')
        ->and($outcome->errorCategory)->toBe('TIMEOUT');
})->with([
    'message' => [['status' => 'DONE', 'outcome' => 'FIFO_FALLBACK', 'error_category' => 'TIMEOUT']],
    'poller' => [null],
]);

it('reads the category and the outcome of a failed solve from its result detail', function () {
    $outcome = solveOutcome('ERROR', [
        'outcome' => 'GENERATION_FAILED', 'failure_reason' => ['error_category' => 'SOLVER_ERROR', 'message' => 'crash'], 'requests' => [],
    ]);

    expect($outcome->failed())->toBeTrue()
        ->and($outcome->outcome)->toBe('GENERATION_FAILED')
        ->and($outcome->errorCategory)->toBe('SOLVER_ERROR');
});

it('reads the category the stale sweep writes at the top level', function () {
    $outcome = solveOutcome('ERROR', ['error_category' => 'TIMEOUT']);

    expect($outcome->failed())->toBeTrue()->and($outcome->errorCategory)->toBe('TIMEOUT');
});

it('falls back to the message when the run has no result detail', function () {
    $outcome = solveOutcome('ERROR', null, ['status' => 'FAILED', 'outcome' => 'GENERATION_FAILED', 'error_category' => 'INTERNAL_ERROR']);

    expect($outcome->failed())->toBeTrue()
        ->and($outcome->outcome)->toBe('GENERATION_FAILED')
        ->and($outcome->errorCategory)->toBe('INTERNAL_ERROR');
});

it('has no category for a solve that found no feasible plan', function () {
    $outcome = solveOutcome('INFEASIBLE', ['outcome' => 'NO_FEASIBLE_PLAN', 'failure_reason' => null, 'requests' => []]);

    expect($outcome->failed())->toBeFalse()
        ->and($outcome->outcome)->toBe('NO_FEASIBLE_PLAN')
        ->and($outcome->errorCategory)->toBeNull();
});
