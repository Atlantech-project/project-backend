<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Enums\UnitType;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Models\User;
use App\Modules\Access\Models\UserRoleAssignment;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Enums\PilotRank;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\PilotProfile;
use App\Modules\MasterData\Models\PilotSchedule;
use App\Modules\MasterData\Models\PortProfile;
use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\Tugboat;
use App\Modules\MasterData\Models\TugMasterProfile;
use App\Modules\MasterData\Models\TugMasterSchedule;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\MasterData\Services\PortClock;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Recommendation\Models\RecommendationOptionTug;
use App\Modules\Recommendation\Models\RecommendationReview;
use App\Modules\Shared\Enums\ComponentType;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Point the default connection at the MySQL schema-test database (docker-compose.yml) and
 * build it from the migrations once per run. SQLite cannot run the CHECK constraints,
 * generated columns and ENUMs the port schema relies on (CT-17).
 */
function useSchemaDatabase(): void
{
    static $migrated = false;

    config([
        'database.default' => 'mysql',
        'database.connections.mysql.database' => env('DB_SCHEMA_TEST_DATABASE', 'atlantech_testing'),
    ]);
    DB::purge('mysql');

    if (! $migrated) {
        Artisan::call('migrate:fresh', ['--database' => 'mysql', '--force' => true]);
        $migrated = true;
    }
}

/**
 * A user holding one active role in the unit the role belongs to (the Harbour Authority and Marine Services units are single;
 * a terminal role gets a new terminal unless `$unit` is given). A null role makes a user with no active role.
 *
 * @param  array<string, mixed>  $attributes  User attributes.
 */
function makeUserWithRole(?Role $role, array $attributes = [], ?OrganizationUnit $unit = null): User
{
    $user = User::factory()->create($attributes);

    if ($role === null) {
        return $user;
    }

    $unit ??= match (true) {
        $role->isTerminalScoped() => OrganizationUnit::factory()->create(),
        in_array($role, [Role::PortGm, Role::PortStaff, Role::MarineSafetyOfficer], true) => OrganizationUnit::query()->where('unit_type', UnitType::HarbourAuthority)->first()
            ?? OrganizationUnit::factory()->harbourAuthority()->create(),
        default => OrganizationUnit::query()->where('unit_type', UnitType::MarineServices)->first()
            ?? OrganizationUnit::factory()->marineServices()->create(),
    };

    UserRoleAssignment::factory()->for($user)->for($unit)->create(['role' => $role, 'unit_type' => $unit->unit_type]);

    return $user;
}

/**
 * Let after-commit work (`ShouldDispatchAfterCommit` events, `afterCommit` jobs and callbacks) run inside a test that wraps itself in
 * `DB::beginTransaction()`: Laravel's testing transaction manager ignores that outer transaction, so a commit of the code's own
 * transaction runs the callbacks and a rollback drops them, as in production. Call it after `useSchemaDatabase()` and before
 * `DB::beginTransaction()`.
 */
function useTestingTransactionManager(): void
{
    $manager = new DatabaseTransactionsManager([DB::getDefaultConnection()]);

    app()->instance('db.transactions', $manager);
    DB::connection()->setTransactionManager($manager);
}

/**
 * The port profile row (id 1) with a real IANA time zone, so `PortClock::today()` works (P2-F3). Call it inside the
 * test transaction.
 */
function usePortProfile(string $timezone = 'Africa/Cairo'): PortProfile
{
    $profile = PortProfile::query()->find(PortClock::PORT_PROFILE_ID);

    if ($profile === null) {
        return PortProfile::factory()->create(['timezone' => $timezone]);
    }

    $profile->update(['timezone' => $timezone]);

    return $profile;
}

/**
 * A pilot (user, active `MARINE_PILOT` role, profile) for the P2-F3 tests.
 *
 * @param  array<string, mixed>  $attributes  User attributes.
 */
function makePilot(PilotRank $rank = PilotRank::Second, array $attributes = []): PilotProfile
{
    $user = makeUserWithRole(Role::MarinePilot, $attributes);

    return PilotProfile::query()->create(['user_id' => $user->id, 'pilot_rank' => $rank])->refresh();
}

/**
 * End the user's active role an hour ago and give them `$role` in the Harbour Authority unit (P2-F3: the profile stays,
 * as after a role change by the Port Admin).
 */
function moveUserToHarbourRole(User $user, Role $role): void
{
    UserRoleAssignment::query()->where('user_id', $user->id)->whereNull('active_to')
        ->update(['active_from' => now()->subDay(), 'active_to' => now()->subHour()]);

    $unit = OrganizationUnit::query()->where('unit_type', UnitType::HarbourAuthority)->first()
        ?? OrganizationUnit::factory()->harbourAuthority()->create();

    UserRoleAssignment::factory()->for($user)->for($unit)->create(['role' => $role, 'unit_type' => $unit->unit_type]);
}

/**
 * A tug master (user, active `TUG_MASTER` role, profile) for the P2-F3 tests, linked to `$tugboat` when given.
 *
 * @param  array<string, mixed>  $attributes  User attributes.
 */
function makeTugMaster(?Tugboat $tugboat = null, array $attributes = []): TugMasterProfile
{
    $user = makeUserWithRole(Role::TugMaster, $attributes);

    return TugMasterProfile::query()->create(['user_id' => $user->id, 'assigned_tugboat_id' => $tugboat?->id])->refresh();
}

/**
 * A confirmed plan with a pilot and a tug task (`confirmedPlan`) and the yard task of a ship at `$terminal` (P5-M4).
 *
 * @return array{plan: OperationalPlan, request: BerthingRequest, berth: PlanComponent, pilot: PlanComponent, tug: PlanComponent, yard: PlanComponent}
 */
function confirmedYardPlan(int $terminalId, ?User $supervisor = null, ?User $pilot = null, ?User $master = null): array
{
    $plan = confirmedPlan($pilot, $master, $terminalId);

    return [...$plan, 'yard' => PlanComponent::factory()->create([
        'operational_plan_id' => $plan['plan']->id,
        'component_type' => ComponentType::TerminalOps,
        'berth_id' => null,
        'terminal_id' => $terminalId,
        'assigned_user_id' => $supervisor?->id,
        'assigned_at' => $supervisor === null ? null : now(),
        'planned_start' => '2027-03-02 06:00:00',
        'planned_end' => '2027-03-03 02:00:00',
    ])->refresh()];
}

/**
 * Another process that runs the statements in a transaction, holds its locks for 0.8 seconds and commits. Returns once it holds them.
 *
 * @param  list<string>  $statements
 */
function heldElsewhere(array $statements): InvokedProcess
{
    $script = <<<'PHP'
        [$dsn, $user, $password, $statements] = json_decode(base64_decode($argv[1]), true);
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->beginTransaction();
        foreach ($statements as $sql) { $pdo->query($sql)->closeCursor(); }
        echo 'ready';
        usleep(800000);
        $pdo->commit();
        echo ' committed';
        PHP;
    $database = config('database.connections.mysql');
    $process = Process::start([PHP_BINARY, '-r', $script, base64_encode(json_encode([
        "mysql:host={$database['host']};port={$database['port']};dbname={$database['database']}",
        $database['username'], (string) $database['password'], $statements,
    ]))]);
    $deadline = microtime(true) + 10;

    while (! str_contains($process->output(), 'ready') && microtime(true) < $deadline) {
        usleep(20_000);
    }

    expect($process->output().$process->errorOutput())->toBe('ready');

    return $process;
}

/**
 * A C-06 completion message as a worker pushes it to queue:ai-results (CT-14), valid against `c06-completion.schema.json`
 * for a `PART1_RUN` DONE · WINDOWS_FOUND unless `$fields` changes it; `$without` names fields to leave out.
 *
 * @param  array<string, mixed>  $fields
 * @param  list<string>  $without
 */
function completionJson(array $fields = [], array $without = []): string
{
    $message = array_merge([
        'contract_version' => '1.0',
        'job_type' => 'PART1_RUN',
        'job_id' => (string) Str::uuid(),
        'run_id' => 1,
        'status' => 'DONE',
        'outcome' => 'WINDOWS_FOUND',
        'error_category' => null,
        'entry_window_proposal_id' => 455,
        'finished_at' => '2026-11-02T09:15:41Z',
        'worker_version' => '0.6.0',
    ], $fields);

    return json_encode(array_diff_key($message, array_flip($without)), JSON_THROW_ON_ERROR);
}

/**
 * A confirmed plan with a berth, a pilot task and one tug task.
 *
 * @return array{plan: OperationalPlan, request: BerthingRequest, berth: PlanComponent, pilot: PlanComponent, tug: PlanComponent}
 */
function confirmedPlan(?User $pilot, ?User $master, ?int $terminalId = null): array
{
    $terminal = $terminalId === null ? Terminal::factory()->create() : Terminal::query()->findOrFail($terminalId);
    $berth = Berth::factory()->create(['status' => 'ACTIVE']);
    DB::table('berth_terminals')->insert(['berth_id' => $berth->id, 'terminal_id' => $terminal->id]);
    $request = BerthingRequest::factory()->create([
        'requested_terminal_id' => $terminal->id,
        'vessel_id' => Vessel::factory()->create(['name' => 'MSC Aurora'])->id,
    ]);
    $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id]);
    $recommendation = Recommendation::factory()->create(['berthing_request_id' => $request->id, 'terminal_id' => $terminal->id, 'entry_window_proposal_id' => $proposal->id, 'status' => 'CONFIRMED']);
    $option = RecommendationOption::factory()->create(['recommendation_id' => $recommendation->id, 'terminal_id' => $terminal->id, 'berth_id' => $berth->id, 'option_rank' => 1]);
    $plan = OperationalPlan::factory()->create(['berthing_request_id' => $request->id, 'recommendation_id' => $recommendation->id, 'recommendation_option_id' => $option->id]);

    $component = fn (ComponentType $type, array $columns): PlanComponent => PlanComponent::factory()->create([
        'operational_plan_id' => $plan->id,
        'component_type' => $type,
        'berth_id' => null,
        'planned_start' => '2027-03-02 06:00:00',
        'planned_end' => '2027-03-02 18:00:00',
        ...$columns,
    ]);

    return [
        'plan' => $plan,
        'request' => $request,
        'berth' => $component(ComponentType::Berth, ['berth_id' => $berth->id]),
        'pilot' => $component(ComponentType::Pilot, ['assigned_user_id' => $pilot?->id, 'assigned_at' => now()]),
        'tug' => $component(ComponentType::Tug, ['tugboat_id' => Tugboat::factory()->create()->id, 'assigned_user_id' => $master?->id, 'assigned_at' => now()]),
    ];
}

/**
 * Put a pilot or a tug master on a shift, by default one that lasts almost the whole port-local day.
 */
function rosterOn(PilotProfile|TugMasterProfile $person, string $date = '2027-03-10', string $from = '00:01:00', string $to = '00:00:00'): void
{
    $shift = PortShift::query()->firstOrCreate(['code' => "S{$from}{$to}"], ['name' => "{$from} to {$to}", 'start_time' => $from, 'end_time' => $to]);
    [$schedule, $column] = $person instanceof PilotProfile ? [PilotSchedule::class, 'pilot_user_id'] : [TugMasterSchedule::class, 'tug_master_user_id'];
    $schedule::factory()->create([$column => $person->user_id, 'shift_date' => $date, 'port_shift_id' => $shift->id]);
}

/**
 * A tug in service whose tug master works on 2027-03-10.
 */
function rosteredTug(): Tugboat
{
    $tug = Tugboat::factory()->create();
    rosterOn(makeTugMaster($tug));

    return $tug;
}

/**
 * A pilot who works on 2027-03-10.
 */
function rosteredPilot(): PilotProfile
{
    $pilot = makePilot();
    rosterOn($pilot);

    return $pilot;
}

/**
 * An option that can be confirmed: at a berth of its own from 08:00 to 16:00 UTC on 2027-03-10, with one tug and a pilot from
 * 08:00 to 09:30.
 *
 * @param  array<string, mixed>  $attributes
 * @param  ?list<Tugboat>  $tugs
 */
function confirmableOption(Recommendation $version, int $rank = 1, array $attributes = [], ?array $tugs = null): RecommendationOption
{
    $berthId = $attributes['berth_id'] ?? Berth::factory()->create()->id;
    DB::table('berth_terminals')->insertOrIgnore(['berth_id' => $berthId, 'terminal_id' => $version->terminal_id]);

    $option = RecommendationOption::factory()->create([
        'recommendation_id' => $version->id,
        'terminal_id' => $version->terminal_id,
        'option_rank' => $rank,
        'berth_id' => $berthId,
        'planned_start' => '2027-03-10 08:00:00',
        'planned_end' => '2027-03-10 16:00:00',
        'pilot_start' => '2027-03-10 08:00:00',
        'pilot_end' => '2027-03-10 09:30:00',
        ...$attributes,
        'pilot_user_id' => array_key_exists('pilot_user_id', $attributes) ? $attributes['pilot_user_id'] : rosteredPilot()->user_id,
    ]);

    foreach ($tugs ?? [rosteredTug()] as $tug) {
        RecommendationOptionTug::factory()->create([
            'option_id' => $option->id, 'tugboat_id' => $tug->id,
            'planned_start' => '2027-03-10 08:00:00', 'planned_end' => '2027-03-10 09:30:00',
        ]);
    }

    return $option->refresh();
}

/**
 * A `RECOMMENDATION_GENERATED` request with a current version that `$reviewer` has read. Add its options with
 * `confirmableOption()`. The port profile must exist (`usePortProfile()`).
 */
function recommendedRequest(?User $reviewer, string $vesselType = 'BULK_CARRIER', string $terminalType = 'NON_CONTAINER'): Recommendation
{
    $type = VesselType::query()->where('code', $vesselType)->first() ?? VesselType::factory()->create(['code' => $vesselType]);
    $request = BerthingRequest::factory()->create([
        'status' => 'RECOMMENDATION_GENERATED',
        'vessel_id' => Vessel::factory()->create(['vessel_type_id' => $type->id])->id,
        'requested_terminal_id' => Terminal::factory()->create(['terminal_type' => $terminalType])->id,
    ]);
    $version = Recommendation::factory()->create([
        'berthing_request_id' => $request->id,
        'terminal_id' => $request->requested_terminal_id,
        'entry_window_proposal_id' => EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id])->id,
    ]);

    if ($reviewer !== null) {
        RecommendationReview::factory()->create(['recommendation_id' => $version->id, 'user_id' => $reviewer->id]);
    }

    return $version->refresh();
}
