<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\BerthTerminal;
use App\Modules\MasterData\Models\ConstraintType;
use App\Modules\MasterData\Models\PilotProfile;
use App\Modules\MasterData\Models\PortProfile;
use App\Modules\MasterData\Models\Tugboat;
use App\Modules\Recommendation\Enums\RationaleFactorType;
use App\Modules\Recommendation\Enums\RecommendationPurpose;
use App\Modules\Recommendation\Enums\RecommendationSource;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\ObjectiveTerm;
use App\Modules\Recommendation\Models\RationaleTemplate;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Recommendation\Models\RecommendationOptionTug;
use App\Modules\Recommendation\Models\RecommendationRationaleFactor;
use App\Modules\Recommendation\Models\RecommendationReview;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;

/*
 * P4-K2: GET /api/v1/berthing-requests/{id}/recommendation (FR-RC-10, FR-RC-12, CT-20, CT-10): the current or an older
 * version with its ranked options, and the review record. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->request = BerthingRequest::factory()->create(['status' => BerthingRequestStatus::RecommendationGenerated]);

    if (PortProfile::query()->find(1) === null) {
        PortProfile::factory()->create(['id' => 1]);
    }
    PortProfile::query()->whereKey(1)->update(['timezone' => 'Africa/Cairo']);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A run that solved (or did not) the given requests, with the job the Backend stored for it.
 *
 * @param  list<array<string, mixed>>  $results  `result_detail.requests[]`.
 */
function part2SolveRunOf(array $requestIds, SolverRunStatus $status = SolverRunStatus::Optimal, array $results = []): SolverRun
{
    $finished = ! in_array($status, [SolverRunStatus::Queued, SolverRunStatus::Running], true);
    $run = SolverRun::factory()->create([
        'status' => $status,
        'finished_at' => $finished ? now() : null,
        'result_detail' => $results === [] ? null : ['requests' => $results],
    ]);
    AiJobDispatch::factory()->create([
        'job_type' => RunJobType::Part2Solve,
        'run_id' => $run->id,
        'payload' => ['trigger_type' => 'NEW_REQUEST', 'triggers' => [['trigger_type' => 'NEW_REQUEST', 'berthing_request_ids' => $requestIds]]],
    ]);

    return $run;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function recommendationVersionOf(BerthingRequest $request, array $attributes = [], ?SolverRun $run = null): Recommendation
{
    $proposal = EntryWindowProposal::query()->where('berthing_request_id', $request->id)->first()
        ?? EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id]);

    return Recommendation::factory()->create([
        'solver_run_id' => ($run ?? part2SolveRunOf([$request->id]))->id,
        'berthing_request_id' => $request->id,
        'terminal_id' => $request->requested_terminal_id,
        'entry_window_proposal_id' => $proposal->id,
        ...$attributes,
    ])->refresh();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function recommendationOptionOf(Recommendation $recommendation, int $rank, array $attributes = []): RecommendationOption
{
    $berth = Berth::factory()->create();
    BerthTerminal::factory()->create(['berth_id' => $berth->id, 'terminal_id' => $recommendation->terminal_id]);

    return RecommendationOption::factory()->create([
        'recommendation_id' => $recommendation->id,
        'terminal_id' => $recommendation->terminal_id,
        'option_rank' => $rank,
        'berth_id' => $berth->id,
        'planned_start' => '2026-11-03 06:00:00',
        'planned_end' => '2026-11-03 18:30:00',
        'service_time_p50_hours' => 12.5,
        ...$attributes,
    ]);
}

function getRecommendation(mixed $test, string $query = '', ?int $requestId = null): TestResponse
{
    return $test->actingAs($test->staff, 'web')
        ->getJson('/api/v1/berthing-requests/'.($requestId ?? $test->request->id).'/recommendation'.$query);
}

it('returns the current version with its options ranked, tugs, pilot, rationale and factors', function () {
    $run = part2SolveRunOf([$this->request->id], SolverRunStatus::Optimal, [
        ['request_id' => $this->request->id, 'outcome' => 'SOLVED', 'binding_constraints' => []],
    ]);
    $version = recommendationVersionOf($this->request, [], $run);
    $template = RationaleTemplate::factory()->create([
        'template_text' => 'Lowest waiting time for {vessel} at berth {berth}, from {etb} with {tug_count} tugs.',
    ]);
    $pilot = PilotProfile::factory()->create();
    $second = recommendationOptionOf($version, 2);
    $first = recommendationOptionOf($version, 1, [
        'pilot_user_id' => $pilot->user_id, 'delay_risk' => 0.2, 'objective_score' => 0.82,
        'rationale_template_id' => $template->id,
        'rationale_params' => ['vessel' => 'MSC Aurora', 'berth' => 'B12', 'etb' => '2026-11-03T06:00:00Z', 'tug_count' => 2],
    ]);
    $tugs = Tugboat::factory()->count(2)->create();
    foreach ($tugs as $tug) {
        RecommendationOptionTug::factory()->create(['option_id' => $first->id, 'tugboat_id' => $tug->id]);
    }
    $wind = ConstraintType::factory()->create(['code' => 'MAX_WIND_KN']);
    $waiting = ObjectiveTerm::factory()->create(['code' => 'WAITING_TIME']);
    RecommendationRationaleFactor::factory()->create([
        'option_id' => $first->id, 'factor_type' => RationaleFactorType::ObjectiveTerm,
        'constraint_type_id' => null, 'objective_term_id' => $waiting->id, 'factor_value' => 1.5, 'display_order' => 2,
    ]);
    RecommendationRationaleFactor::factory()->create(['option_id' => $first->id, 'constraint_type_id' => $wind->id, 'display_order' => 1]);

    getRecommendation($this)->assertOk()
        ->assertJsonPath('run', ['id' => $run->id, 'status' => 'OPTIMAL', 'outcome' => 'SOLVED', 'reason_code' => null])
        ->assertJsonPath('recommendation_id', $version->id)
        ->assertJsonPath('version', VersionToken::of($version))
        ->assertJsonPath('version_no', 1)
        ->assertJsonPath('status', 'PENDING_REVIEW')
        ->assertJsonPath('source', 'AI')
        ->assertJsonPath('purpose', 'INITIAL')
        ->assertJsonPath('binding_constraints', [])
        ->assertJsonPath('options.0.id', $first->id)
        ->assertJsonPath('options.0.rank', 1)
        ->assertJsonPath('options.0.berth', ['id' => $first->berth_id, 'code' => $first->berth->code])
        ->assertJsonPath('options.0.planned_start', '2026-11-03T06:00:00.000000Z')
        ->assertJsonPath('options.0.pilot', ['id' => $pilot->user_id])
        ->assertJsonPath('options.0.tugs', [['id' => $tugs[0]->id], ['id' => $tugs[1]->id]])
        ->assertJsonPath('options.0.service_time_p50_hours', 12.5)
        ->assertJsonPath('options.0.delay_risk', 0.2)
        ->assertJsonPath('options.0.rationale', 'Lowest waiting time for MSC Aurora at berth B12, from 2026-11-03 08:00 with 2 tugs.')
        ->assertJsonPath('options.0.factors.0.code', 'MAX_WIND_KN')
        ->assertJsonPath('options.0.factors.1.type', 'OBJECTIVE_TERM')
        ->assertJsonPath('options.0.factors.1.code', 'WAITING_TIME')
        ->assertJsonPath('options.1.id', $second->id)
        ->assertJsonPath('options.1.pilot', null)
        ->assertJsonPath('options.1.tugs', [])
        ->assertJsonPath('options.1.delay_risk', null)
        ->assertJsonPath('options.1.rationale', null);
});

it('keeps the wording of an inactive template version and gives no text when a value is missing', function () {
    $version = recommendationVersionOf($this->request);
    $old = RationaleTemplate::factory()->create(['template_text' => 'Berth {berth}.', 'is_active' => false]);
    recommendationOptionOf($version, 1, ['rationale_template_id' => $old->id, 'rationale_params' => ['berth' => 'B1']]);
    recommendationOptionOf($version, 2, ['rationale_template_id' => $old->id, 'rationale_params' => ['vessel' => 'X']]);
    $timed = RationaleTemplate::factory()->create(['template_text' => 'From {etb}.']);
    recommendationOptionOf($version, 3, ['rationale_template_id' => $timed->id, 'rationale_params' => ['etb' => 'soon']]);

    getRecommendation($this)->assertOk()
        ->assertJsonPath('options.0.rationale', 'Berth B1.')
        ->assertJsonPath('options.1.rationale', null)
        ->assertJsonPath('options.2.rationale', null);
});

it('converts window times and gives no text for a blank, relative or boolean value', function () {
    $version = recommendationVersionOf($this->request);
    $window = RationaleTemplate::factory()->create(['template_text' => 'From {window_start} to {window_end}.']);
    $timed = RationaleTemplate::factory()->create(['template_text' => 'From {etb}.']);
    $named = RationaleTemplate::factory()->create(['template_text' => 'Berth {berth}.']);
    recommendationOptionOf($version, 1, [
        'rationale_template_id' => $window->id,
        'rationale_params' => ['window_start' => '2026-11-03T04:00:00Z', 'window_end' => '2026-11-03T09:00:00+00:00'],
    ]);
    recommendationOptionOf($version, 2, ['rationale_template_id' => $timed->id, 'rationale_params' => ['etb' => '']]);
    recommendationOptionOf($version, 3, ['rationale_template_id' => $timed->id, 'rationale_params' => ['etb' => 'tomorrow']]);
    recommendationOptionOf($version, 4, ['rationale_template_id' => $named->id, 'rationale_params' => ['berth' => '  ']]);
    recommendationOptionOf($version, 5, ['rationale_template_id' => $named->id, 'rationale_params' => ['berth' => true]]);

    getRecommendation($this)->assertOk()
        ->assertJsonPath('options.0.rationale', 'From 2026-11-03 06:00 to 2026-11-03 11:00.')
        ->assertJsonPath('options.1.rationale', null)
        ->assertJsonPath('options.2.rationale', null)
        ->assertJsonPath('options.3.rationale', null)
        ->assertJsonPath('options.4.rationale', null);
});

it('reports a run the sweeper marked stale as a failed generation', function () {
    $run = part2SolveRunOf([$this->request->id], SolverRunStatus::Error);
    $run->forceFill(['result_detail' => ['error_category' => 'TIMEOUT']])->save();

    getRecommendation($this)->assertOk()
        ->assertJsonPath('run.outcome', 'GENERATION_FAILED')
        ->assertJsonPath('binding_constraints', [])
        ->assertJsonPath('recommendation_id', null);
});

it('returns the current version by default and an older one by version_no', function () {
    $old = recommendationVersionOf($this->request, ['status' => RecommendationStatus::Replaced]);
    $current = recommendationVersionOf($this->request, ['source' => RecommendationSource::Fifo]);
    recommendationVersionOf(BerthingRequest::factory()->create());

    getRecommendation($this)->assertOk()
        ->assertJsonPath('recommendation_id', $current->id)
        ->assertJsonPath('version_no', 2)
        ->assertJsonPath('source', 'FIFO')
        ->assertJsonPath('versions.*.recommendation_id', [$current->id, $old->id])
        ->assertJsonPath('versions.*.version_no', [2, 1])
        ->assertJsonPath('versions.1.status', 'REPLACED');

    getRecommendation($this, '?version_no=1')->assertOk()
        ->assertJsonPath('recommendation_id', $old->id)
        ->assertJsonPath('version_no', 1)
        ->assertJsonPath('status', 'REPLACED');

    getRecommendation($this, '?version_no=3')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    getRecommendation($this, '?version_no=0')->assertUnprocessable();
    getRecommendation($this, '?version_no=abc')->assertUnprocessable();
});

it('keeps the confirmed version current until a delay re-plan is confirmed', function () {
    $confirmed = recommendationVersionOf($this->request, ['status' => RecommendationStatus::Confirmed]);
    $proposal = recommendationVersionOf($this->request, ['purpose' => RecommendationPurpose::DelayReplan]);

    getRecommendation($this)->assertOk()
        ->assertJsonPath('recommendation_id', $confirmed->id)
        ->assertJsonPath('versions.0.recommendation_id', $proposal->id);
    getRecommendation($this, '?version_no=2')->assertOk()->assertJsonPath('recommendation_id', $proposal->id);

    $confirmed->forceFill(['status' => RecommendationStatus::Replaced])->save();
    $proposal->forceFill(['status' => RecommendationStatus::Confirmed])->save();

    getRecommendation($this)->assertOk()->assertJsonPath('recommendation_id', $proposal->id);
});

it('returns a FIFO fallback with the failed run and its outcome', function () {
    $run = part2SolveRunOf([$this->request->id], SolverRunStatus::Error, [
        ['request_id' => $this->request->id, 'outcome' => 'FIFO_FALLBACK', 'binding_constraints' => []],
    ]);
    recommendationVersionOf($this->request, ['source' => RecommendationSource::Fifo], $run);

    getRecommendation($this)->assertOk()
        ->assertJsonPath('run.status', 'ERROR')
        ->assertJsonPath('run.outcome', 'FIFO_FALLBACK')
        ->assertJsonPath('source', 'FIFO');
});

it('gives the binding constraints of this request only when no plan is feasible', function () {
    $mine = ['kind' => 'STRUCTURAL', 'constraint_type_code' => 'MAX_LOA', 'detail' => 'No berth accepts LOA 366 m'];
    $run = part2SolveRunOf([$this->request->id, $this->request->id + 500], SolverRunStatus::Infeasible, [
        ['request_id' => $this->request->id + 500, 'outcome' => 'NO_FEASIBLE_PLAN', 'binding_constraints' => [['constraint_type_code' => 'MAX_DRAFT']]],
        ['request_id' => $this->request->id, 'outcome' => 'NO_FEASIBLE_PLAN', 'binding_constraints' => [$mine]],
    ]);

    getRecommendation($this)->assertOk()->assertExactJson([
        'run' => ['id' => $run->id, 'status' => 'INFEASIBLE', 'outcome' => 'NO_FEASIBLE_PLAN', 'reason_code' => null],
        'recommendation_id' => null, 'version' => null, 'version_no' => null, 'status' => null, 'source' => null, 'purpose' => null,
        'binding_constraints' => [$mine], 'options' => [], 'versions' => [],
    ]);
    expect(RecommendationReview::query()->count())->toBe(0);
});

it('keeps the current version while a newer run finds no plan, fails or still runs', function (SolverRunStatus $status, ?string $outcome, array $results) {
    $version = recommendationVersionOf($this->request);
    $latest = part2SolveRunOf([$this->request->id], $status, array_map(
        fn (array $result): array => ['request_id' => $this->request->id, ...$result], $results
    ));

    getRecommendation($this)->assertOk()
        ->assertJsonPath('run.id', $latest->id)
        ->assertJsonPath('run.outcome', $outcome)
        ->assertJsonPath('recommendation_id', $version->id);
})->with([
    'no plan' => [SolverRunStatus::Infeasible, 'NO_FEASIBLE_PLAN', [['outcome' => 'NO_FEASIBLE_PLAN']]],
    'failed without rows' => [SolverRunStatus::Error, 'GENERATION_FAILED', []],
    'queued' => [SolverRunStatus::Queued, null, []],
    'running' => [SolverRunStatus::Running, null, []],
]);

it('gives the reason of a request left out of the solve', function () {
    part2SolveRunOf([$this->request->id], SolverRunStatus::Optimal, [
        ['request_id' => $this->request->id, 'outcome' => 'NOT_SOLVED', 'reason_code' => 'MISSING_MOVES', 'binding_constraints' => []],
    ]);

    getRecommendation($this)->assertOk()
        ->assertJsonPath('run.outcome', 'NOT_SOLVED')
        ->assertJsonPath('run.reason_code', 'MISSING_MOVES');
});

it('records who viewed which version, once per second', function () {
    $this->freezeSecond();
    $old = recommendationVersionOf($this->request, ['status' => RecommendationStatus::Replaced]);
    $current = recommendationVersionOf($this->request);
    $colleague = makeUserWithRole(Role::PortStaff);

    getRecommendation($this)->assertOk();
    getRecommendation($this)->assertOk();
    getRecommendation($this, '?version_no=1')->assertOk();
    $this->actingAs($colleague, 'web')->getJson("/api/v1/berthing-requests/{$this->request->id}/recommendation")->assertOk();

    $reviews = RecommendationReview::query()->get()
        ->map(fn (RecommendationReview $review): array => [$review->recommendation_id, $review->user_id])->all();

    expect($reviews)->toEqualCanonicalizing([
        [$current->id, $this->staff->id], [$old->id, $this->staff->id], [$current->id, $colleague->id],
    ]);
});

it('answers 404 NOT_FOUND for a request that was never solved and for an unknown request', function () {
    part2SolveRunOf([$this->request->id + 1]);

    getRecommendation($this)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    getRecommendation($this, '', $this->request->id + 1000)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('refuses a guest with 401 and every other role with 403, recording nothing', function () {
    recommendationVersionOf($this->request);
    $url = "/api/v1/berthing-requests/{$this->request->id}/recommendation";

    $this->getJson($url)->assertUnauthorized();

    foreach (Role::cases() as $role) {
        if ($role === Role::PortStaff) {
            continue;
        }

        $this->actingAs(makeUserWithRole($role), 'web')->getJson($url)->assertForbidden();
    }

    expect(RecommendationReview::query()->count())->toBe(0);
});

it('does not query more when there are more options', function () {
    $version = recommendationVersionOf($this->request);
    $template = RationaleTemplate::factory()->create(['template_text' => 'Fixed text.']);
    $fullOption = function (int $rank) use ($version, $template): void {
        $option = recommendationOptionOf($version, $rank, [
            'rationale_template_id' => $template->id, 'pilot_user_id' => PilotProfile::factory()->create()->user_id,
        ]);
        RecommendationOptionTug::factory()->create(['option_id' => $option->id, 'tugboat_id' => Tugboat::factory()->create()->id]);
        RecommendationRationaleFactor::factory()->create(['option_id' => $option->id]);
    };
    $fullOption(1);

    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        getRecommendation($this)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    getRecommendation($this)->assertOk();
    $one = $count();
    $fullOption(2);
    $fullOption(3);

    expect($count())->toBe($one);
});

it('matches the Recommendation schema of the OpenAPI file', function () {
    $version = recommendationVersionOf($this->request);
    $option = recommendationOptionOf($version, 1);
    RecommendationRationaleFactor::factory()->create(['option_id' => $option->id]);

    $body = getRecommendation($this)->assertOk()->json();
    $schema = Yaml::parseFile(base_path('openapi/port-api.yaml'))['components']['schemas']['Recommendation'];
    $option = $schema['properties']['options']['items'];

    expect(array_keys($body))->toEqualCanonicalizing($schema['required'])
        ->and(array_keys($body['run']))->toEqualCanonicalizing($schema['properties']['run']['required'])
        ->and(array_keys($body['options'][0]))->toEqualCanonicalizing($option['required'])
        ->and(array_keys($body['options'][0]['factors'][0]))->toEqualCanonicalizing($option['properties']['factors']['items']['required'])
        ->and(array_keys($body['versions'][0]))->toEqualCanonicalizing($schema['properties']['versions']['items']['required']);
});
