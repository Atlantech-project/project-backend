<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Completion\CompletionSource;
use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Events\AiResultHandled;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\Baplie\Enums\BaplieParseRunOutcome;
use App\Modules\Baplie\Events\BaplieParseFinished;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\Realtime\Sse\SseEventStore;
use App\Modules\Recommendation\Events\Part2RequestResolved;
use App\Modules\Recommendation\Models\Part1Run;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
 * P3-I4 steps 8 and 10: the domain events that become CT-05 SSE events, stored only after the commit.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();

    Redis::connection()->del(config('realtime.stream_key'));
    $this->store = app(SseEventStore::class);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * @return list<array{event: string, data: array<string, mixed>, terminal: int|null}>
 */
function storedEvents(): array
{
    return array_map(fn ($entry) => [
        'event' => $entry->event,
        'data' => json_decode($entry->data, true),
        'terminal' => $entry->audience->terminalId,
    ], app(SseEventStore::class)->wait('0-0', 10));
}

it('stores REQUEST_STATUS_CHANGED for the request\'s terminal after the transition commits', function () {
    $request = BerthingRequest::factory()->create(['status' => S::Submitted])->refresh();

    app(BerthingRequestTransitions::class)->transition($request, S::NeedsRevision, makeUserWithRole(Role::PortStaff), 'POST /api/v1/test', 'Cargo missing');

    [$event] = storedEvents();

    expect(storedEvents())->toHaveCount(1)
        ->and($event['event'])->toBe('REQUEST_STATUS_CHANGED')
        ->and($event['data'])->toMatchArray(['entity' => 'berthing_request', 'id' => $request->id, 'status' => 'NEEDS_REVISION'])
        ->and($event['terminal'])->toBe($request->requested_terminal_id);
});

it('stores nothing when the transition rolls back', function () {
    $request = BerthingRequest::factory()->create(['status' => S::Submitted])->refresh();

    expect(fn () => app(BerthingRequestTransitions::class)->transition(
        $request, S::NeedsRevision, makeUserWithRole(Role::PortStaff), 'POST /api/v1/test', 'Cargo missing',
        fn () => throw new RuntimeException('extra write failed'),
    ))->toThrow(RuntimeException::class);

    expect(storedEvents())->toBe([]);
});

it('stores BAPLIE_PARSED with the request and the outcome', function () {
    $request = BerthingRequest::factory()->create();
    $file = BaplieFile::factory()->create(['berthing_request_id' => $request->id, 'vessel_id' => $request->vessel_id]);

    BaplieParseFinished::dispatch($file->id, $request->id, BaplieParseRunOutcome::Quarantined);

    expect(storedEvents())->toBe([[
        'event' => 'BAPLIE_PARSED',
        'data' => storedEvents()[0]['data'],
        'terminal' => $request->requested_terminal_id,
    ]])
        ->and(storedEvents()[0]['data'])->toMatchArray(['entity' => 'baplie_file', 'id' => $file->id, 'berthing_request_id' => $request->id, 'outcome' => 'QUARANTINED']);
});

it('stores RUN_FAILED for a failed Part 1 run and a failed BAPLIE parse, and leaves a solve to its requests', function () {
    $request = BerthingRequest::factory()->create();
    $part1 = Part1Run::factory()->create(['berthing_request_id' => $request->id]);
    $parse = BaplieParseRun::factory()->create(['baplie_file_id' => BaplieFile::factory()->create(['berthing_request_id' => $request->id, 'vessel_id' => $request->vessel_id])->id]);

    AiRunFailed::dispatch(RunJobType::Part1Run, $part1->id, 'TIMEOUT', CompletionSource::Poller);
    AiRunFailed::dispatch(RunJobType::BaplieParse, $parse->id, null, CompletionSource::Message);
    AiRunFailed::dispatch(RunJobType::Part2Solve, 999, 'SOLVER_ERROR', CompletionSource::Message);

    expect(array_map(fn (array $event) => [$event['event'], $event['data']['id'], $event['data']['run_type'], $event['data']['error_category']], storedEvents()))
        ->toBe([
            ['RUN_FAILED', $request->id, 'PART1', 'TIMEOUT'],
            ['RUN_FAILED', $request->id, 'BAPLIE', null],
        ]);
});

it('stores ENTRY_WINDOW_READY when a Part 1 run finishes with an outcome, and not for a failed run', function () {
    $request = BerthingRequest::factory()->create();
    $run = Part1Run::factory()->create(['berthing_request_id' => $request->id, 'status' => 'DONE', 'outcome' => 'NO_FEASIBLE_WINDOW']);

    AiResultHandled::dispatch(CompletionJobType::Part1Run, $run->id, null, CompletionSource::Message, 'DONE', 'NO_FEASIBLE_WINDOW');
    AiResultHandled::dispatch(CompletionJobType::Part1Run, $run->id, null, CompletionSource::Message, 'FAILED', null);

    expect(storedEvents())->toHaveCount(1)
        ->and(storedEvents()[0]['data'])->toMatchArray([
            'entity' => 'berthing_request', 'id' => $request->id, 'outcome' => 'NO_FEASIBLE_WINDOW', 'entry_window_proposal_id' => null,
        ]);
});

it('stores RECOMMENDATION_READY for a solved request, with the status of the request', function () {
    $request = BerthingRequest::factory()->create(['status' => S::RecommendationGenerated]);

    Part2RequestResolved::dispatch(2302, $request->id, 880);

    [$event] = storedEvents();
    expect(storedEvents())->toHaveCount(1)
        ->and($event['event'])->toBe('RECOMMENDATION_READY')
        ->and($event['terminal'])->toBe($request->requested_terminal_id)
        ->and(array_diff_key($event['data'], ['at' => null]))->toBe([
            'entity' => 'berthing_request', 'id' => $request->id, 'recommendation_id' => 880, 'status' => 'RECOMMENDATION_GENERATED',
        ]);
});

it('stores RUN_FAILED PART2 for a request without a recommendation', function (?string $errorCategory) {
    $request = BerthingRequest::factory()->create(['status' => S::EntryWindowConfirmed]);

    Part2RequestResolved::dispatch(2302, $request->id, null, $errorCategory);

    [$event] = storedEvents();
    expect(storedEvents())->toHaveCount(1)
        ->and($event['event'])->toBe('RUN_FAILED')
        ->and($event['terminal'])->toBe($request->requested_terminal_id)
        ->and(array_diff_key($event['data'], ['at' => null]))->toBe([
            'entity' => 'berthing_request', 'id' => $request->id, 'run_type' => 'PART2', 'error_category' => $errorCategory,
        ]);
})->with(['the run failed' => 'SOLVER_ERROR', 'no feasible plan' => null]);

it('stores no Part 2 event when the completion rolls back', function () {
    $request = BerthingRequest::factory()->create();

    expect(fn () => DB::transaction(function () use ($request): void {
        Part2RequestResolved::dispatch(2302, $request->id, 880);

        throw new RuntimeException('the completion failed');
    }))->toThrow(RuntimeException::class);

    expect(storedEvents())->toBe([]);
});
