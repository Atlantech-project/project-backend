<?php

use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\CompletionRouter;
use App\Modules\AiBridge\Completion\CompletionValidator;
use App\Modules\AiBridge\Completion\RoutingResult;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestStatusHistory;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Enums\RecommendationPurpose;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Events\Part2RequestResolved;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\Part2TriggerInbox;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/*
 * P4-K1 step 5: the PART2_SOLVE completion (CT-14, CT-10). The worker wrote the recommendations and `result_detail`; the
 * Backend moves the requests, audits the replaced versions, announces each request and sends the held triggers.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    $this->publisher = AiJobPublisher::fake();
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
    $this->resolved = [];
    Event::listen(Part2RequestResolved::class, fn (Part2RequestResolved $event) => $this->resolved[] = [
        $event->berthingRequestId, $event->recommendationId, $event->errorCategory,
    ]);
});

afterEach(function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::rollBack();
    DB::disconnect();
});

function solvedRequest(S $status = S::EntryWindowConfirmed): BerthingRequest
{
    return BerthingRequest::factory()->create(['status' => $status])->refresh();
}

/**
 * @param  list<BerthingRequest>  $requests
 */
function sentRun(array $requests): SolverRun
{
    $run = SolverRun::factory()->create();
    AiJobDispatch::factory()->create(['job_type' => RunJobType::Part2Solve, 'run_id' => $run->id, 'payload' => [
        'trigger_type' => 'NEW_REQUEST',
        'triggers' => [['trigger_type' => 'NEW_REQUEST', 'berthing_request_ids' => array_column($requests, 'id')]],
    ]]);

    return $run;
}

/**
 * What the worker writes for a solved request.
 *
 * @param  array<string, mixed>  $fields
 */
function recommendationOf(SolverRun $run, BerthingRequest $request, array $fields = []): Recommendation
{
    return Recommendation::factory()->create($fields + ['solver_run_id' => $run->id, 'berthing_request_id' => $request->id]);
}

/**
 * @param  list<array{0: BerthingRequest, 1: ?int}>  $results  Each request and its recommendation id.
 * @param  array<string, mixed>|null  $failure
 */
function finishRun(SolverRun $run, SolverRunStatus $status, string $outcome, array $results, ?array $failure = null): void
{
    $run->forceFill(['status' => $status, 'started_at' => now()->subMinute(), 'finished_at' => now(), 'result_detail' => [
        'outcome' => $outcome,
        'failure_reason' => $failure,
        'requests' => array_map(fn (array $result): array => [
            'request_id' => $result[0]->id,
            'outcome' => $result[1] === null ? 'NO_FEASIBLE_PLAN' : 'SOLVED',
            'purpose' => 'INITIAL',
            'recommendation_id' => $result[1],
            'options_count' => $result[1] === null ? 0 : 1,
            'binding_constraints' => [],
        ], $results),
    ]])->save();
}

/**
 * The completion as the poller sees it: everything comes from the database.
 */
function pollSolve(SolverRun $run): RoutingResult
{
    return app(CompletionRouter::class)->route(CompletionMessage::forRun(RunJobType::Part2Solve, $run->id));
}

it('moves a solved request to RECOMMENDATION_GENERATED as the system and announces it', function () {
    $request = solvedRequest();
    $run = sentRun([$request]);
    $recommendation = recommendationOf($run, $request);
    finishRun($run, SolverRunStatus::Optimal, 'SOLVED', [[$request, $recommendation->id]]);

    $message = completionJson(['job_type' => 'PART2_SOLVE', 'run_id' => $run->id, 'outcome' => 'SOLVED'], ['entry_window_proposal_id']);
    $result = app(CompletionRouter::class)->route(app(CompletionValidator::class)->parse($message));

    $history = BerthingRequestStatusHistory::query()->where('berthing_request_id', $request->id)->latest('id')->firstOrFail();
    expect($result)->toBe(RoutingResult::Handled)
        ->and($request->fresh()->status)->toBe(S::RecommendationGenerated)
        ->and($history->to_status)->toBe(S::RecommendationGenerated)
        ->and($history->changed_by)->toBeNull()
        ->and($this->resolved)->toBe([[$request->id, $recommendation->id, null]]);
});

it('announces a new version of a request that already has one, with no transition', function () {
    $request = solvedRequest(S::RecommendationGenerated);
    $run = sentRun([$request]);
    $recommendation = recommendationOf($run, $request);
    finishRun($run, SolverRunStatus::Feasible, 'SOLVED', [[$request, $recommendation->id]]);

    expect(pollSolve($run))->toBe(RoutingResult::Handled)
        ->and(BerthingRequestStatusHistory::query()->where('berthing_request_id', $request->id)->count())->toBe(0)
        ->and($this->resolved)->toBe([[$request->id, $recommendation->id, null]]);
});

it('leaves a request that changed status during the solve and still handles the run', function (S $status) {
    [$moved, $waiting] = [solvedRequest($status), solvedRequest()];
    $run = sentRun([$moved, $waiting]);
    $recommendations = [recommendationOf($run, $moved), recommendationOf($run, $waiting)];
    finishRun($run, SolverRunStatus::Optimal, 'SOLVED', [[$moved, $recommendations[0]->id], [$waiting, $recommendations[1]->id]]);
    Log::spy();

    expect(pollSolve($run))->toBe(RoutingResult::Handled)
        ->and($moved->fresh()->status)->toBe($status)
        ->and($waiting->fresh()->status)->toBe(S::RecommendationGenerated)
        ->and($this->resolved)->toBe([[$waiting->id, $recommendations[1]->id, null]]);
    Log::shouldHaveReceived('warning')->once();
})->with(['window reopened' => S::CustomsApproved, 'cancelled' => S::Cancelled, 'plan confirmed' => S::PlanConfirmed]);

it('announces nothing for a request without a plan that changed status during the solve', function (S $status, SolverRunStatus $end, string $outcome) {
    [$moved, $waiting] = [solvedRequest($status), solvedRequest()];
    $run = sentRun([$moved, $waiting]);
    finishRun($run, $end, $outcome, []);
    Log::spy();

    expect(pollSolve($run))->toBe(RoutingResult::Handled)
        ->and($moved->fresh()->status)->toBe($status)
        ->and(array_column($this->resolved, 0))->toBe([$waiting->id]);
    Log::shouldHaveReceived('warning')->once();
})->with(['window reopened' => S::CustomsApproved, 'cancelled' => S::Cancelled, 'plan confirmed' => S::PlanConfirmed])
    ->with(['no plan' => [SolverRunStatus::Infeasible, 'NO_FEASIBLE_PLAN'], 'failure' => [SolverRunStatus::Error, 'GENERATION_FAILED']]);

it('moves only the solved requests of a partial solve and announces the others without a category', function () {
    [$solved, $unsolved, $unlisted] = [solvedRequest(), solvedRequest(), solvedRequest()];
    $run = sentRun([$solved, $unsolved, $unlisted]);
    $recommendation = recommendationOf($run, $solved);
    finishRun($run, SolverRunStatus::Optimal, 'PARTIALLY_SOLVED', [[$unsolved, null], [$solved, $recommendation->id]]);

    pollSolve($run);

    expect($solved->fresh()->status)->toBe(S::RecommendationGenerated)
        ->and($unsolved->fresh()->status)->toBe(S::EntryWindowConfirmed)
        ->and($this->resolved)->toBe([[$solved->id, $recommendation->id, null], [$unsolved->id, null, null], [$unlisted->id, null, null]]);
});

it('handles a FIFO fallback as a result, not as a failure', function () {
    [$planned, $refused] = [solvedRequest(), solvedRequest()];
    $run = sentRun([$planned, $refused]);
    $recommendation = recommendationOf($run, $planned, ['source' => 'FIFO']);
    finishRun($run, SolverRunStatus::Error, 'FIFO_FALLBACK', [[$planned, $recommendation->id], [$refused, null]], ['error_category' => 'TIMEOUT', 'message' => 'time limit']);

    pollSolve($run);

    expect($planned->fresh()->status)->toBe(S::RecommendationGenerated)
        ->and($this->resolved)->toBe([[$planned->id, $recommendation->id, null], [$refused->id, null, null]]);
});

it('announces every sent request of a failed run with its category', function (?array $detail, string $category) {
    [$first, $second] = [solvedRequest(), solvedRequest(S::RecommendationGenerated)];
    $run = sentRun([$first, $second]);
    $run->forceFill(['status' => SolverRunStatus::Error, 'started_at' => now(), 'finished_at' => now(), 'result_detail' => $detail])->save();

    expect(pollSolve($run))->toBe(RoutingResult::Handled)
        ->and($first->fresh()->status)->toBe(S::EntryWindowConfirmed)
        ->and($second->fresh()->status)->toBe(S::RecommendationGenerated)
        ->and($this->resolved)->toBe([[$first->id, null, $category], [$second->id, null, $category]]);
})->with([
    'the worker' => [['outcome' => 'GENERATION_FAILED', 'failure_reason' => ['error_category' => 'SOLVER_ERROR', 'message' => 'x'], 'requests' => []], 'SOLVER_ERROR'],
    'the stale sweep' => [['error_category' => 'TIMEOUT'], 'TIMEOUT'],
    'no category' => [null, 'INTERNAL_ERROR'],
]);

it('audits the version the worker replaced and writes nothing to recommendations', function () {
    $request = solvedRequest(S::RecommendationGenerated);
    $oldest = recommendationOf(SolverRun::factory()->create(), $request, ['status' => RecommendationStatus::Replaced]);
    $previous = recommendationOf(SolverRun::factory()->create(), $request, ['status' => RecommendationStatus::Replaced]);
    $run = sentRun([$request]);
    $recommendation = recommendationOf($run, $request);
    finishRun($run, SolverRunStatus::Optimal, 'SOLVED', [[$request, $recommendation->id]]);
    $rows = fn () => DB::table('recommendations')->whereIn('id', [$oldest->id, $previous->id, $recommendation->id])->get()->toArray();
    $before = $rows();

    pollSolve($run);

    $audit = AuditLog::query()->where('entity_type', 'recommendations')->sole();
    expect($audit->entity_id)->toBe($previous->id)
        ->and($audit->action)->toBe(AuditLogAction::StatusChange)
        ->and($audit->actor_id)->toBeNull()
        ->and($audit->before_state)->toBe(['status' => 'PENDING_REVIEW'])
        ->and($audit->after_state)->toEqual(['status' => 'REPLACED', 'replaced_by_recommendation_id' => $recommendation->id])
        ->and($rows())->toEqual($before);
});

it('does not audit a previous version that was closed another way', function () {
    $request = solvedRequest();
    recommendationOf(SolverRun::factory()->create(), $request, ['status' => RecommendationStatus::Rejected]);
    $run = sentRun([$request]);
    finishRun($run, SolverRunStatus::Optimal, 'SOLVED', [[$request, recommendationOf($run, $request)->id]]);

    pollSolve($run);

    expect(AuditLog::query()->where('entity_type', 'recommendations')->count())->toBe(0);
});

it('leaves a DELAY_REPLAN proposal to P5-O7', function () {
    $request = solvedRequest(S::PlanConfirmed);
    $run = sentRun([$request]);
    $proposal = recommendationOf($run, $request, ['purpose' => RecommendationPurpose::DelayReplan]);
    finishRun($run, SolverRunStatus::Optimal, 'SOLVED', [[$request, $proposal->id]]);

    expect(pollSolve($run))->toBe(RoutingResult::Handled)
        ->and($request->fresh()->status)->toBe(S::PlanConfirmed)
        ->and($this->resolved)->toBe([]);
});

it('treats a recommendation id that is not of this run and request as unsolved', function () {
    [$request, $other] = [solvedRequest(), solvedRequest()];
    $run = sentRun([$request, $other]);
    $ofOther = recommendationOf($run, $other);
    finishRun($run, SolverRunStatus::Optimal, 'SOLVED', [[$request, $ofOther->id], [$other, 999_999_999]]);
    Log::spy();

    expect(pollSolve($run))->toBe(RoutingResult::Handled)
        ->and($request->fresh()->status)->toBe(S::EntryWindowConfirmed)
        ->and($this->resolved)->toBe([[$request->id, null, null], [$other->id, null, null]]);
    Log::shouldHaveReceived('error')->twice();
});

it('handles a run without a dispatch row from its result alone', function () {
    $request = solvedRequest();
    $run = SolverRun::factory()->create();
    finishRun($run, SolverRunStatus::Optimal, 'SOLVED', [[$request, recommendationOf($run, $request)->id]]);

    expect(pollSolve($run))->toBe(RoutingResult::Handled)
        ->and($request->fresh()->status)->toBe(S::RecommendationGenerated);
});

it('sends the triggers held during the solve once it is handled, and ignores a second completion', function (SolverRunStatus $status, string $outcome) {
    [$request, $late] = [solvedRequest(), solvedRequest()];
    $run = sentRun([$request]);
    DB::transaction(fn () => app(Part2TriggerInbox::class)->submit(Part2Trigger::newRequest([$late->id])));
    $this->publisher->assertNothingPublished();
    finishRun($run, $status, $outcome, []);

    expect(pollSolve($run))->toBe(RoutingResult::Handled)->and(pollSolve($run))->toBe(RoutingResult::Skipped);

    $sent = $this->publisher->published(AiJobType::Part2Solve);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['payload']['triggers'][0]['berthing_request_ids'])->toBe([$late->id])
        ->and(Part2HeldTrigger::query()->count())->toBe(0)
        ->and($this->resolved)->toHaveCount(1);
})->with([
    'no plan' => [SolverRunStatus::Infeasible, 'NO_FEASIBLE_PLAN'],
    'failure' => [SolverRunStatus::Error, 'GENERATION_FAILED'],
]);
