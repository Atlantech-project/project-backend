<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Environment\Enums\ForecastRunProviderRank;
use App\Modules\Environment\Enums\ForecastRunPullType;
use App\Modules\Environment\Models\ForecastRun;
use App\Modules\Environment\Models\TideConstituentSet;
use App\Modules\Environment\Models\TidePredictionRun;
use App\Modules\MasterData\Models\ConstraintType;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Enums\Part1RunOutcome;
use App\Modules\Recommendation\Models\BlockedPeriod;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;

/*
 * P4-J1: GET /api/v1/berthing-requests/{id}/part1-result (FR-EW-07, FR-EW-09, CT-20, DEC-07): the latest Part 1 run with
 * its windows, blocked periods and data sources. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->request = BerthingRequest::factory()->create(['status' => BerthingRequestStatus::CustomsApproved]);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A proposal of the request with a forecast from the secondary provider and a tide run of a named constituent set.
 */
function part1Proposal(BerthingRequest $request): EntryWindowProposal
{
    $forecast = ForecastRun::factory()->create([
        'source' => 'Open-Meteo', 'pull_type' => ForecastRunPullType::OnDemand, 'provider_rank' => ForecastRunProviderRank::Secondary,
        'berthing_request_id' => $request->id, 'data_stale' => true, 'pulled_at' => '2026-11-02 10:00:00',
    ]);
    $tide = TidePredictionRun::factory()->create([
        'constituent_set_id' => TideConstituentSet::factory()->create(['version_label' => 'TIDE-2026-A'])->id,
        'computed_at' => '2026-11-02 00:00:00',
    ]);

    return EntryWindowProposal::factory()->create([
        'berthing_request_id' => $request->id, 'forecast_run_id' => $forecast->id,
        'tide_prediction_run_id' => $tide->id, 'peak_congestion_score' => 0.41,
    ])->refresh();
}

/**
 * @param  array<string, mixed>  $columns  Columns the worker writes, so they are not fillable.
 */
function part1RunOf(BerthingRequest $request, array $columns = []): Part1Run
{
    $run = Part1Run::factory()->create(['berthing_request_id' => $request->id]);
    $run->forceFill($columns)->save();

    return $run->refresh();
}

function part1Done(BerthingRequest $request, Part1RunOutcome $outcome, ?EntryWindowProposal $proposal = null): Part1Run
{
    return part1RunOf($request, [
        'status' => RunStatus::Done, 'outcome' => $outcome,
        'entry_window_proposal_id' => $proposal?->id, 'finished_at' => '2026-11-02 10:02:14',
    ]);
}

function part1Blocked(EntryWindowProposal $proposal, string $start, string $end, ConstraintType $type): void
{
    BlockedPeriod::factory()->create([
        'proposal_id' => $proposal->id, 'period_start' => $start, 'period_end' => $end, 'limiting_constraint_type_id' => $type->id,
    ]);
}

function getPart1Result(mixed $test, ?int $requestId = null): TestResponse
{
    return $test->actingAs($test->staff, 'web')
        ->getJson('/api/v1/berthing-requests/'.($requestId ?? $test->request->id).'/part1-result');
}

it('returns the windows, blocked periods and data sources of a run that found windows', function () {
    $proposal = part1Proposal($this->request);
    $later = FeasibleWindow::factory()->create([
        'proposal_id' => $proposal->id, 'window_start' => '2026-11-04 04:00:00', 'window_end' => '2026-11-04 09:00:00',
    ]);
    $earlier = FeasibleWindow::factory()->create([
        'proposal_id' => $proposal->id, 'window_start' => '2026-11-03 04:00:00', 'window_end' => '2026-11-03 09:00:00', 'confidence' => 0.87,
    ]);
    $wind = ConstraintType::factory()->create(['code' => 'MAX_WIND']);
    part1Blocked($proposal, '2026-11-03 09:00:00', '2026-11-03 13:00:00', $wind);
    $run = part1Done($this->request, Part1RunOutcome::WindowsFound, $proposal);

    getPart1Result($this)->assertOk()->assertExactJson([
        'run' => ['id' => $run->id, 'status' => 'DONE', 'outcome' => 'WINDOWS_FOUND', 'finished_at' => '2026-11-02T10:02:14.000000Z'],
        'proposal' => ['id' => $proposal->id, 'version' => VersionToken::of($proposal), 'status' => 'PROPOSED', 'peak_congestion_score' => 0.41, 'confirmed_window_id' => null],
        'windows' => [
            ['id' => $earlier->id, 'window_start' => '2026-11-03T04:00:00.000000Z', 'window_end' => '2026-11-03T09:00:00.000000Z', 'confidence' => 0.87],
            ['id' => $later->id, 'window_start' => '2026-11-04T04:00:00.000000Z', 'window_end' => '2026-11-04T09:00:00.000000Z', 'confidence' => null],
        ],
        'blocked_periods' => [
            ['period_start' => '2026-11-03T09:00:00.000000Z', 'period_end' => '2026-11-03T13:00:00.000000Z', 'limiting_constraint' => ['id' => $wind->id, 'code' => 'MAX_WIND']],
        ],
        'data_sources' => [
            ['kind' => 'FORECAST', 'source' => 'Open-Meteo', 'provider_rank' => 'SECONDARY', 'pulled_at' => '2026-11-02T10:00:00.000000Z', 'data_stale' => true],
            ['kind' => 'TIDE', 'source' => 'TIDE-2026-A', 'provider_rank' => null, 'pulled_at' => '2026-11-02T00:00:00.000000Z', 'data_stale' => false],
        ],
    ]);
});

it('names the window that staff confirmed', function () {
    $proposal = part1Proposal($this->request);
    [, $chosen] = FeasibleWindow::factory()->count(2)->create(['proposal_id' => $proposal->id]);
    part1Done($this->request, Part1RunOutcome::WindowsFound, $proposal);
    $proposal->update([
        'status' => EntryWindowProposalStatus::Confirmed, 'confirmed_window_id' => $chosen->id,
        'confirmed_by' => $this->staff->id, 'confirmed_at' => now(),
    ]);

    getPart1Result($this)->assertOk()
        ->assertJsonPath('proposal.status', 'CONFIRMED')
        ->assertJsonPath('proposal.confirmed_window_id', $chosen->id);
});

it('returns the proposal and its blocked periods with no windows when no window is feasible', function () {
    $proposal = part1Proposal($this->request);
    $wind = ConstraintType::factory()->create(['code' => 'MAX_WIND']);
    $wave = ConstraintType::factory()->create(['code' => 'MAX_WAVE']);
    part1Blocked($proposal, '2026-11-05 00:00:00', '2026-11-06 00:00:00', $wave);
    part1Blocked($proposal, '2026-11-03 00:00:00', '2026-11-05 00:00:00', $wind);
    part1Done($this->request, Part1RunOutcome::NoFeasibleWindow, $proposal);

    getPart1Result($this)->assertOk()
        ->assertJsonPath('run.outcome', 'NO_FEASIBLE_WINDOW')
        ->assertJsonPath('proposal.id', $proposal->id)
        ->assertJsonPath('windows', [])
        ->assertJsonPath('blocked_periods.0.limiting_constraint.code', 'MAX_WIND')
        ->assertJsonPath('blocked_periods.1.limiting_constraint.code', 'MAX_WAVE')
        ->assertJsonCount(2, 'data_sources');
});

it('tells missing environmental data apart from no feasible window', function () {
    $run = part1Done($this->request, Part1RunOutcome::EnvDataUnavailable);

    getPart1Result($this)->assertOk()->assertExactJson([
        'run' => ['id' => $run->id, 'status' => 'DONE', 'outcome' => 'ENV_DATA_UNAVAILABLE', 'finished_at' => '2026-11-02T10:02:14.000000Z'],
        'proposal' => null, 'windows' => [], 'blocked_periods' => [], 'data_sources' => [],
    ]);
});

it('returns the status and empty results of a run that has no result', function (RunStatus $status) {
    part1RunOf($this->request, ['status' => $status]);

    getPart1Result($this)->assertOk()
        ->assertJsonPath('run.status', $status->value)
        ->assertJsonPath('run.outcome', null)
        ->assertJsonPath('proposal', null)
        ->assertJsonPath('windows', [])
        ->assertJsonPath('blocked_periods', [])
        ->assertJsonPath('data_sources', []);
})->with([RunStatus::Queued, RunStatus::Running, RunStatus::Failed]);

it('shows only the latest run of this request', function () {
    $proposal = part1Proposal($this->request);
    part1Done($this->request, Part1RunOutcome::WindowsFound, $proposal);
    $latest = part1RunOf($this->request);
    part1Done(BerthingRequest::factory()->create(), Part1RunOutcome::EnvDataUnavailable);

    getPart1Result($this)->assertOk()
        ->assertJsonPath('run.id', $latest->id)
        ->assertJsonPath('proposal', null)
        ->assertJsonPath('windows', []);
});

it('answers 404 NOT_FOUND for a request with no run and for an unknown request', function () {
    getPart1Result($this)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    getPart1Result($this, $this->request->id + 1000)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('refuses a guest with 401 and every other role with 403', function () {
    part1RunOf($this->request);
    $url = "/api/v1/berthing-requests/{$this->request->id}/part1-result";

    $this->getJson($url)->assertUnauthorized();

    foreach (Role::cases() as $role) {
        if ($role === Role::PortStaff) {
            continue;
        }

        $this->actingAs(makeUserWithRole($role), 'web')->getJson($url)->assertForbidden();
    }
});

it('matches the Part1Result schema of the OpenAPI file', function () {
    $proposal = part1Proposal($this->request);
    FeasibleWindow::factory()->create(['proposal_id' => $proposal->id]);
    part1Blocked($proposal, '2026-11-03 09:00:00', '2026-11-03 13:00:00', ConstraintType::factory()->create());
    part1Done($this->request, Part1RunOutcome::WindowsFound, $proposal);

    $body = getPart1Result($this)->assertOk()->json();
    $schema = Yaml::parseFile(base_path('openapi/port-api.yaml'))['components']['schemas']['Part1Result'];
    $properties = $schema['properties'];

    expect(array_keys($body))->toEqualCanonicalizing($schema['required'])
        ->and(array_keys($body['run']))->toEqualCanonicalizing($properties['run']['required'])
        ->and(array_keys($body['proposal']))->toEqualCanonicalizing($properties['proposal']['required'])
        ->and(array_keys($body['windows'][0]))->toEqualCanonicalizing($properties['windows']['items']['required'])
        ->and(array_keys($body['blocked_periods'][0]))->toEqualCanonicalizing($properties['blocked_periods']['items']['required'])
        ->and(array_keys($body['data_sources'][0]))->toEqualCanonicalizing($properties['data_sources']['items']['required']);
});
