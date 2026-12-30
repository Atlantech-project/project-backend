<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Models\User;
use App\Modules\Dispatch\Services\SupervisorAssignment;
use App\Modules\Dispatch\Services\TaskAssignment;
use App\Modules\Execution\Models\ActualStatusUpdate;
use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Models\TerminalSupervisorSchedule;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Plan\Models\PlanComponent;
use App\Modules\Shared\Enums\ComponentType;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/*
 * P5-M5: `terminal-ops:assign-from-roster`. One supervisor on shift: the system assigns, and moves the task at each shift change.
 * Several or nobody: the officer. Times are Cairo time (UTC+2 in March); the ship stays from 06:00 on 2 March to 02:00 on 3 March.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    usePortProfile('Africa/Cairo');
    PortShift::query()->update(['is_active' => false]);
    $this->night = PortShift::factory()->create(['start_time' => '00:00:00', 'end_time' => '08:00:00']);
    $this->day = PortShift::factory()->create(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    $this->evening = PortShift::factory()->create(['start_time' => '16:00:00', 'end_time' => '00:00:00']);

    $this->unit = OrganizationUnit::factory()->create();
    $this->officer = makeUserWithRole(Role::TerminalOfficer, unit: $this->unit);
    foreach (['ali', 'samir', 'mahmoud', 'omar'] as $name) {
        $this->{$name} = makeUserWithRole(Role::TerminalSupervisor, ['name' => ucfirst($name)], $this->unit);
    }

    atCairoTime('2027-03-01 10:00');
    $this->task = shipAtBerth();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/** Moves the clock to a Cairo time. */
function atCairoTime(string $cairoTime): void
{
    test()->travelTo(CarbonImmutable::parse($cairoTime, 'Africa/Cairo')->utc());
}

function shipAtBerth(string $from = '2027-03-02 06:00', string $to = '2027-03-03 02:00'): PlanComponent
{
    $task = confirmedYardPlan(test()->unit->terminal_id)['yard'];
    $task->update([
        'planned_start' => CarbonImmutable::parse($from, 'Africa/Cairo')->utc(),
        'planned_end' => CarbonImmutable::parse($to, 'Africa/Cairo')->utc(),
    ]);

    return $task;
}

function rosterDay(string $date, PortShift $shift, User ...$supervisors): void
{
    foreach ($supervisors as $supervisor) {
        TerminalSupervisorSchedule::factory()->create([
            'terminal_id' => test()->unit->terminal_id, 'supervisor_user_id' => $supervisor->id, 'shift_date' => $date,
            'port_shift_id' => $shift->id, 'created_by' => test()->officer->id,
        ]);
    }
}

function runRoster(): void
{
    test()->artisan('terminal-ops:assign-from-roster')->assertSuccessful();
}

function officerPicks(User $supervisor, ?PlanComponent $task = null): void
{
    $task = ($task ?? test()->task)->fresh();
    app(SupervisorAssignment::class)->assign($task->terminal_id, $supervisor->id, [['id' => $task->id, 'version' => VersionToken::of($task)]], test()->officer, 'POST /x');
}

function reportYardWork(string $status): void
{
    ActualStatusUpdate::factory()->create([
        'plan_component_id' => test()->task->id, 'component_type' => ComponentType::TerminalOps, 'status' => $status,
        'reported_by' => test()->task->fresh()->assigned_user_id,
    ]);
}

/**
 * Who is on the ship, and why it needs the officer, as the office reads it.
 *
 * @return array{string|null, string|null}
 */
function onTheShip(): array
{
    app('auth')->forgetGuards();
    $task = collect(test()->actingAs(test()->officer, 'web')->getJson('/api/v1/terminals/'.test()->unit->terminal_id.'/operations-tasks')->assertOk()->json('data'))
        ->firstWhere('id', test()->task->id);

    return [$task['supervisor']['name'] ?? null, $task['attention']];
}

it('follows the shifts of a ship that stays through three of them', function () {
    rosterDay('2027-03-02', $this->night, $this->ali);
    rosterDay('2027-03-02', $this->day, $this->samir);
    rosterDay('2027-03-02', $this->evening, $this->mahmoud, $this->omar);
    rosterDay('2027-03-03', $this->night, $this->ali);

    runRoster();
    expect(onTheShip())->toBe(['Ali', null])
        ->and($this->task->fresh()->assigned_by)->toBeNull();

    atCairoTime('2027-03-02 07:59');
    reportYardWork('STARTED');
    runRoster();
    expect(onTheShip())->toBe(['Ali', null]);

    atCairoTime('2027-03-02 08:00');
    runRoster();
    expect(onTheShip())->toBe(['Samir', null]);

    atCairoTime('2027-03-02 16:00');
    runRoster();
    expect(onTheShip())->toBe(['Samir', 'SHIFT_ENDED']);

    atCairoTime('2027-03-02 16:05');
    officerPicks($this->omar);
    runRoster();
    expect(onTheShip())->toBe(['Omar', null]);

    atCairoTime('2027-03-03 00:00');
    runRoster();
    expect(onTheShip())->toBe(['Ali', null]);

    // The ship leaves late: the work goes on after its planned end, and the next shift takes it.
    rosterDay('2027-03-03', $this->day, $this->samir);
    atCairoTime('2027-03-03 08:01');
    runRoster();
    expect(onTheShip())->toBe(['Samir', null])
        ->and(ActualStatusUpdate::query()->sole()->status)->toBe('STARTED');
});

it('audits an automatic assignment without a user, and tells both tablets', function () {
    rosterDay('2027-03-02', $this->night, $this->ali);
    runRoster();
    rosterDay('2027-03-02', $this->day, $this->samir);
    atCairoTime('2027-03-02 08:00');
    runRoster();

    $audit = AuditLog::query()->where('entity_type', 'plan_components')->orderByDesc('id')->first();

    expect($audit->actor_id)->toBeNull()
        ->and($audit->before_state['assigned_user_id'])->toBe($this->ali->id)
        ->and($audit->after_state['assigned_user_id'])->toBe($this->samir->id)
        ->and(DB::table('task_labels')->where('user_id', $this->ali->id)->value('label'))->toBe('OVERRIDDEN');
});

it('changes nothing on a second run', function () {
    rosterDay('2027-03-02', $this->night, $this->ali);
    runRoster();
    $version = VersionToken::of($this->task->fresh());
    $this->travel(1)->minutes();
    runRoster();

    expect(VersionToken::of($this->task->fresh()))->toBe($version);
});

it('leaves a new ship to the officer when its first shift has several supervisors or none', function (array $names) {
    rosterDay('2027-03-02', $this->night, ...array_map(fn (string $name): User => $this->{$name}, $names));
    runRoster();

    expect(onTheShip())->toBe([null, 'UNASSIGNED']);
})->with(['several' => [['ali', 'samir']], 'none' => [[]]]);

it('lets the present supervisor go on when they are one of several on the new shift', function () {
    rosterDay('2027-03-02', $this->night, $this->ali);
    rosterDay('2027-03-02', $this->day, $this->samir, $this->ali);
    runRoster();
    atCairoTime('2027-03-02 08:00');
    runRoster();

    expect(onTheShip())->toBe(['Ali', null]);
});

it('keeps the old supervisor and asks for the officer when nobody is on the new shift', function () {
    rosterDay('2027-03-02', $this->night, $this->ali);
    runRoster();
    atCairoTime('2027-03-02 08:00');
    runRoster();

    expect(onTheShip())->toBe(['Ali', 'SHIFT_ENDED']);
});

it('keeps the officer\'s choice until the end of the shift in which the work starts', function () {
    rosterDay('2027-03-02', $this->night, $this->ali);
    rosterDay('2027-03-02', $this->day, $this->samir);
    officerPicks($this->omar);

    runRoster();
    atCairoTime('2027-03-02 07:59');
    runRoster();
    expect(onTheShip())->toBe(['Omar', null]);

    atCairoTime('2027-03-02 08:00');
    expect(onTheShip())->toBe(['Omar', 'SHIFT_ENDED']);
    runRoster();
    expect(onTheShip())->toBe(['Samir', null]);
});

it('keeps the present supervisor for one more shift when the officer chooses them again', function () {
    rosterDay('2027-03-02', $this->night, $this->ali);
    rosterDay('2027-03-02', $this->day, $this->samir);
    rosterDay('2027-03-02', $this->evening, $this->mahmoud);
    runRoster();
    atCairoTime('2027-03-02 08:00');
    officerPicks($this->ali);
    runRoster();
    expect(onTheShip())->toBe(['Ali', null]);

    atCairoTime('2027-03-02 16:00');
    runRoster();
    expect(onTheShip())->toBe(['Mahmoud', null]);
});

it('keeps the officer\'s choice for its shift when that person starts a little early', function (bool $isOnTheRoster) {
    $this->task->update(['planned_start' => CarbonImmutable::parse('2027-03-02 08:00', 'Africa/Cairo')->utc()]);
    rosterDay('2027-03-02', $this->night, $this->ali);
    rosterDay('2027-03-02', $this->day, $this->samir, ...($isOnTheRoster ? [$this->omar] : []));
    officerPicks($this->omar);

    atCairoTime('2027-03-02 07:50');
    reportYardWork('STARTED');
    foreach (['07:51', '08:00', '15:59'] as $time) {
        atCairoTime("2027-03-02 {$time}");
        runRoster();
        expect(onTheShip())->toBe(['Omar', null], $time);
    }
})->with(['one of two on the shift' => [true], 'not on the roster' => [false]]);

it('leaves a ship with the supervisor of the roster who starts it a little early', function () {
    $this->task->update(['planned_start' => CarbonImmutable::parse('2027-03-02 08:00', 'Africa/Cairo')->utc()]);
    rosterDay('2027-03-02', $this->night, $this->ali);
    rosterDay('2027-03-02', $this->day, $this->samir);
    runRoster();

    atCairoTime('2027-03-02 07:50');
    reportYardWork('STARTED');
    foreach (['07:51', '08:00'] as $time) {
        atCairoTime("2027-03-02 {$time}");
        runRoster();
        expect(onTheShip())->toBe(['Samir', null], $time);
    }
});

it('follows a change of the roster during the shift, whether the work started early or not', function (string $startedAt) {
    rosterDay('2027-03-02', $this->night, $this->ali);
    runRoster();
    atCairoTime("2027-03-02 {$startedAt}");
    reportYardWork('STARTED');

    atCairoTime('2027-03-02 06:10');
    rosterDay('2027-03-02', $this->night, $this->samir);
    TerminalSupervisorSchedule::query()->where('supervisor_user_id', $this->ali->id)->delete();
    runRoster();

    expect(onTheShip())->toBe(['Samir', null]);
})->with(['before the planned 06:00' => ['05:50'], 'after it' => ['06:05']]);

it('follows the shifts of a ship that came many hours early', function () {
    rosterDay('2027-03-02', $this->night, $this->ali);
    rosterDay('2027-03-01', $this->evening, $this->samir);
    runRoster();
    $this->travel(1)->minutes();
    reportYardWork('STARTED');
    runRoster();
    expect(onTheShip())->toBe(['Ali', null]);

    atCairoTime('2027-03-01 16:00');
    runRoster();
    expect(onTheShip())->toBe(['Samir', null]);

    atCairoTime('2027-03-02 00:00');
    runRoster();
    expect(onTheShip())->toBe(['Ali', null]);
});

it('ends the officer\'s choice with the shift of the start when the ship comes more than one shift early', function () {
    $this->task->update(['planned_start' => CarbonImmutable::parse('2027-03-03 08:00', 'Africa/Cairo')->utc(), 'planned_end' => CarbonImmutable::parse('2027-03-03 20:00', 'Africa/Cairo')->utc()]);
    rosterDay('2027-03-01', $this->evening, $this->samir);
    officerPicks($this->omar);
    atCairoTime('2027-03-01 12:00');
    reportYardWork('STARTED');
    runRoster();
    expect(onTheShip())->toBe(['Omar', null]);

    atCairoTime('2027-03-01 16:00');
    expect(onTheShip())->toBe(['Omar', 'SHIFT_ENDED']);
    runRoster();
    expect(onTheShip())->toBe(['Samir', null]);
});

it('keeps the officer\'s choice for a ship that comes in the shift just before, whatever lies between the two', function (bool $hasGap, string $startedAt) {
    $this->day->update(['is_active' => ! $hasGap]);
    $this->task->update(['planned_start' => CarbonImmutable::parse('2027-03-02 17:00', 'Africa/Cairo')->utc()]);
    rosterDay('2027-03-02', $this->day, $this->samir);
    rosterDay('2027-03-02', $this->evening, $this->mahmoud);
    officerPicks($this->omar);
    atCairoTime("2027-03-02 {$startedAt}");
    reportYardWork('STARTED');

    foreach ([$startedAt, '15:59', '16:00', '23:59'] as $time) {
        atCairoTime("2027-03-02 {$time}");
        runRoster();
        expect(onTheShip())->toBe(['Omar', null], $time);
    }
})->with(['back to back' => [false, '09:00'], 'a gap between, start in the shift' => [true, '07:00'], 'a gap between, start in the gap' => [true, '10:00']]);

it('ends a choice made while the work already ran with that shift, for good', function () {
    officerPicks($this->ali);
    $this->travel(1)->minutes();
    reportYardWork('STARTED');
    $this->travel(1)->minutes();
    officerPicks($this->omar);
    expect(onTheShip())->toBe(['Omar', null]);

    foreach (['2027-03-01 16:00', '2027-03-02 05:59', '2027-03-02 06:00', '2027-03-02 07:59'] as $time) {
        atCairoTime($time);
        expect(onTheShip())->toBe(['Omar', 'SHIFT_ENDED'], $time);
    }
});

it('follows a shift over midnight, also on the nights the clock changes', function (string $evening, string $lastMinute, string $morning) {
    PortShift::query()->update(['is_active' => false]);
    $overnight = PortShift::factory()->create(['start_time' => '22:00:00', 'end_time' => '06:00:00']);
    $day = PortShift::factory()->create(['start_time' => '06:00:00', 'end_time' => '14:00:00']);
    $start = CarbonImmutable::parse($evening, 'UTC');
    $this->task->update(['planned_start' => $start, 'planned_end' => $start->addDay()]);
    $date = $start->setTimezone('Africa/Cairo');
    rosterDay($date->toDateString(), $overnight, $this->ali);
    rosterDay($date->addDay()->toDateString(), $day, $this->samir);

    foreach ([[$evening, 'Ali'], [$lastMinute, 'Ali'], [$morning, 'Samir']] as [$time, $name]) {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
        runRoster();
        expect(onTheShip())->toBe([$name, null], $time);
    }
})->with([
    'eight hours' => ['2027-03-02 20:00', '2027-03-03 03:59', '2027-03-03 04:00'],
    'seven hours, the clock goes forward' => ['2027-04-29 20:00', '2027-04-30 02:59', '2027-04-30 03:00'],
    'nine hours, the clock goes back' => ['2027-10-28 19:00', '2027-10-29 03:59', '2027-10-29 04:00'],
]);

it('gives the ship of a supervisor who left to the one on shift, also after an officer chose them', function () {
    rosterDay('2027-03-02', $this->night, $this->ali, $this->samir);
    officerPicks($this->ali);
    $this->ali->update(['is_active' => false]);
    expect(onTheShip())->toBe(['Ali', 'SUPERVISOR_UNAVAILABLE']);

    // Ali is still on the roster, but covers nothing any more.
    runRoster();
    expect(onTheShip())->toBe(['Samir', null]);
});

it('follows a change of the roster', function () {
    rosterDay('2027-03-02', $this->night, $this->ali);
    runRoster();
    TerminalSupervisorSchedule::query()->delete();
    rosterDay('2027-03-02', $this->night, $this->samir);
    runRoster();

    expect(onTheShip())->toBe(['Samir', null]);
});

it('uses only the roster of the ship\'s terminal', function () {
    $elsewhere = OrganizationUnit::factory()->create();
    $stranger = makeUserWithRole(Role::TerminalSupervisor, unit: $elsewhere);
    TerminalSupervisorSchedule::factory()->create(['terminal_id' => $elsewhere->terminal_id, 'supervisor_user_id' => $stranger->id, 'shift_date' => '2027-03-02', 'port_shift_id' => $this->night->id]);
    runRoster();

    expect(onTheShip())->toBe([null, 'UNASSIGNED']);
});

it('leaves finished work and ended plans alone', function (string $case) {
    rosterDay('2027-03-02', $this->night, $this->ali);
    runRoster();
    $case === 'done'
        ? reportYardWork('DONE')
        : $this->task->operationalPlan->update(['status' => OperationalPlanStatus::Cancelled]);
    rosterDay('2027-03-02', $this->day, $this->samir);
    atCairoTime('2027-03-02 08:00');
    runRoster();

    expect($this->task->fresh()->assigned_user_id)->toBe($this->ali->id);
})->with(['done', 'cancelled']);

it('changes nothing while no shift runs, and lets the officer\'s choice stand until one does', function () {
    $this->day->update(['is_active' => false]);
    rosterDay('2027-03-02', $this->night, $this->ali);
    rosterDay('2027-03-02', $this->evening, $this->mahmoud);
    runRoster();
    atCairoTime('2027-03-02 09:00');
    runRoster();
    expect(onTheShip())->toBe(['Ali', 'SHIFT_ENDED']);

    officerPicks($this->omar);
    runRoster();
    expect(onTheShip())->toBe(['Omar', null]);

    atCairoTime('2027-03-02 16:00');
    runRoster();
    expect(onTheShip())->toBe(['Mahmoud', null]);
});

it('does not bring back a choice made between two shifts when the next day has the same gap', function () {
    $this->day->update(['is_active' => false]);
    atCairoTime('2027-03-02 09:00');
    officerPicks($this->omar);
    expect(onTheShip())->toBe(['Omar', null]);

    foreach (['2027-03-02 16:00', '2027-03-03 09:00'] as $time) {
        atCairoTime($time);
        expect(onTheShip())->toBe(['Omar', 'SHIFT_ENDED'], $time);
    }
});

it('goes on with the other ships when one fails, reports the failure and ends as failed', function () {
    Exceptions::fake();
    $other = shipAtBerth('2027-03-02 07:00');
    rosterDay('2027-03-02', $this->night, $this->ali);
    $real = app(TaskAssignment::class);
    $this->mock(TaskAssignment::class)->shouldReceive('assign')->andReturnUsing(function (PlanComponent $task, User $person, ?User $actor) use ($real): void {
        throw_if($task->id === $this->task->id, new RuntimeException('broken ship'));
        $real->assign($task, $person, $actor);
    });

    $this->artisan('terminal-ops:assign-from-roster')->assertFailed();

    expect($this->task->fresh()->assigned_user_id)->toBeNull()
        ->and($other->fresh()->assigned_user_id)->toBe($this->ali->id);
    Exceptions::assertReported(fn (RuntimeException $failure): bool => $failure->getMessage() === 'broken ship');
});

it('runs every minute', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'terminal-ops:assign-from-roster'));

    expect($event->expression)->toBe('* * * * *')->and($event->withoutOverlapping)->toBeTrue()->and($event->onOneServer)->toBeTrue();
});
