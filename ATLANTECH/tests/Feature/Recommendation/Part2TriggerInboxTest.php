<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Enums\ChangedResourceType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\FeasibleWindow;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\Part2TriggerInbox;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/*
 * P4-K1: the Part 2 triggers are stored with their cause, held while a solve is active and sent merged (CT-10).
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->publisher = AiJobPublisher::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->bulkCarrier = VesselType::factory()->create(['code' => 'BULK_CARRIER']);
    $this->containerShip = VesselType::factory()->create(['code' => 'CONTAINER']);
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
});

afterEach(function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::rollBack();
    DB::disconnect();
});

function requestFor(S $status = S::EntryWindowConfirmed, ?VesselType $type = null): BerthingRequest
{
    return BerthingRequest::factory()->create([
        'status' => $status,
        'vessel_id' => Vessel::factory()->create(['vessel_type_id' => ($type ?? test()->bulkCarrier)->id])->id,
    ]);
}

function confirmWindow(BerthingRequest $request, string $end): void
{
    $proposal = EntryWindowProposal::factory()->create(['berthing_request_id' => $request->id]);
    $window = FeasibleWindow::factory()->create(['proposal_id' => $proposal->id, 'window_start' => '2020-01-01 00:00:00', 'window_end' => $end]);
    DB::table('entry_window_proposals')->where('id', $proposal->id)->update([
        'status' => 'CONFIRMED', 'confirmed_window_id' => $window->id, 'confirmed_by' => test()->staff->id, 'confirmed_at' => now(),
    ]);
}

function submitTrigger(Part2Trigger ...$triggers): void
{
    DB::transaction(function () use ($triggers): void {
        foreach ($triggers as $trigger) {
            app(Part2TriggerInbox::class)->submit($trigger);
        }
    });
}

/**
 * @return list<array<string, mixed>> The payload of every solve sent, oldest first.
 */
function solvesSent(): array
{
    return array_column(test()->publisher->published(AiJobType::Part2Solve), 'payload');
}

function finishSolve(SolverRunStatus $status): void
{
    SolverRun::query()->latest('id')->firstOrFail()->forceFill(['status' => $status, 'finished_at' => now()])->save();
}

it('sends a trigger as soon as its change commits when no solve is active', function () {
    $request = requestFor();

    DB::transaction(function () use ($request): void {
        app(Part2TriggerInbox::class)->submit(Part2Trigger::newRequest([$request->id]));

        expect(SolverRun::query()->count())->toBe(0);
    });

    // toEqual: MySQL reorders the keys of the stored payload.
    expect(solvesSent())->toEqual([[
        'trigger_type' => 'NEW_REQUEST',
        'triggers' => [['trigger_type' => 'NEW_REQUEST', 'berthing_request_ids' => [$request->id]]],
    ]])->and(Part2HeldTrigger::query()->count())->toBe(0);
});

it('keeps nothing of a change that rolls back', function () {
    $request = requestFor();

    expect(fn () => DB::transaction(function () use ($request): void {
        app(Part2TriggerInbox::class)->submit(Part2Trigger::newRequest([$request->id]));

        throw new RuntimeException('the change failed');
    }))->toThrow(RuntimeException::class);

    expect(Part2HeldTrigger::query()->count())->toBe(0)->and(SolverRun::query()->count())->toBe(0);
    $this->publisher->assertNothingPublished();
});

it('holds the triggers of an active solve and sends them merged when it ends', function (SolverRunStatus $end) {
    [$first, $new, $regenerated, $changed] = [requestFor(), requestFor(), requestFor(S::RecommendationGenerated), requestFor()];
    submitTrigger(Part2Trigger::newRequest([$first->id]));

    submitTrigger(Part2Trigger::newRequest([$new->id, $changed->id]));
    submitTrigger(Part2Trigger::manual([$regenerated->id], $this->staff->id, 'after the cargo update'));
    submitTrigger(Part2Trigger::resourceChange([$changed->id], [['type' => ChangedResourceType::Tug, 'id' => 7]]));

    expect(solvesSent())->toHaveCount(1)->and(Part2HeldTrigger::query()->count())->toBe(3);

    finishSolve($end);
    $run = app(Part2TriggerInbox::class)->sendHeld();

    expect($run->triggered_by)->toBe($this->staff->id)
        ->and(Part2HeldTrigger::query()->count())->toBe(0)
        ->and(solvesSent())->toHaveCount(2)
        ->and(solvesSent()[1])->toEqual([
            'trigger_type' => 'RESOURCE_CHANGE',
            'triggers' => [
                ['trigger_type' => 'RESOURCE_CHANGE', 'berthing_request_ids' => [$changed->id], 'changed_resources' => [['type' => 'TUG', 'id' => 7]]],
                ['trigger_type' => 'MANUAL', 'berthing_request_ids' => [$regenerated->id], 'requested_by_user_id' => $this->staff->id, 'context_note' => 'after the cargo update'],
                ['trigger_type' => 'NEW_REQUEST', 'berthing_request_ids' => [$new->id]],
            ],
        ]);
})->with(['success' => SolverRunStatus::Optimal, 'failure' => SolverRunStatus::Error]);

it('sends the triggers of one transaction as one solve', function () {
    [$first, $second] = [requestFor(), requestFor()];

    submitTrigger(Part2Trigger::newRequest([$first->id]), Part2Trigger::newRequest([$second->id]));

    expect(solvesSent())->toHaveCount(1)
        ->and(solvesSent()[0]['triggers'][0]['berthing_request_ids'])->toBe([$first->id, $second->id]);
});

it('sends a request only in the statuses its trigger type allows', function (Closure $trigger, array $allowed) {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');

    foreach (S::cases() as $status) {
        $request = requestFor($status);
        submitTrigger($trigger($request->id));

        expect(solvesSent())->toHaveCount(in_array($status, $allowed, true) ? 1 : 0, $status->value)
            ->and(Part2HeldTrigger::query()->count())->toBe(0);

        SolverRun::query()->delete();
        $this->publisher = AiJobPublisher::fake();
    }
})->with([
    'NEW_REQUEST' => [fn (int $id) => Part2Trigger::newRequest([$id]), [S::EntryWindowConfirmed, S::RecommendationGenerated]],
    'MANUAL' => [fn (int $id) => Part2Trigger::manual([$id], test()->staff->id), [S::EntryWindowConfirmed, S::RecommendationGenerated]],
    'RESOURCE_CHANGE' => [
        fn (int $id) => Part2Trigger::resourceChange([$id], [['type' => ChangedResourceType::Berth, 'id' => 12]]),
        [S::EntryWindowConfirmed, S::RecommendationGenerated],
    ],
    'REPLAN' => [fn (int $id) => Part2Trigger::replan($id, 311), [S::PlanConfirmed]],
]);

it('drops only the requests that went stale while the trigger was held', function () {
    [$stale, $waiting] = [requestFor(S::PlanConfirmed), requestFor()];

    submitTrigger(Part2Trigger::newRequest([$stale->id, $waiting->id]));

    expect(solvesSent()[0]['triggers'][0]['berthing_request_ids'])->toBe([$waiting->id]);
});

it('sends a new container request only with an ACTIVE BAPLIE', function (?BaplieFileStatus $baplie, int $solves) {
    $request = requestFor(type: $this->containerShip);

    if ($baplie !== null) {
        BaplieFile::factory()->create(['berthing_request_id' => $request->id, 'vessel_id' => $request->vessel_id, 'status' => $baplie]);
    }

    submitTrigger(Part2Trigger::newRequest([$request->id]));

    expect(solvesSent())->toHaveCount($solves)->and(Part2HeldTrigger::query()->count())->toBe(0);
})->with([
    'no file' => [null, 0],
    'STAGED' => [BaplieFileStatus::Staged, 0],
    'ACTIVE' => [BaplieFileStatus::Active, 1],
]);

it('ends the horizon a buffer after the last confirmed window, or after now when the windows are past', function (array $ends, string $expected) {
    $this->travelTo('2027-03-01 06:00:00');
    config(['ai.part2_horizon_buffer_days' => 7]);
    $requests = array_map(function (string $end): BerthingRequest {
        $request = requestFor();
        confirmWindow($request, $end);

        return $request;
    }, $ends);

    submitTrigger(Part2Trigger::newRequest(array_column($requests, 'id')));

    $run = SolverRun::query()->sole();
    expect($run->horizon_start->toDateTimeString())->toBe('2027-03-01 06:00:00')
        ->and($run->horizon_end->toDateTimeString())->toBe($expected);
})->with([
    'two windows' => [['2027-03-10 12:00:00', '2027-03-04 09:00:00'], '2027-03-17 12:00:00'],
    'a past window' => [['2027-02-20 12:00:00'], '2027-03-08 06:00:00'],
]);

it('keeps the trigger and does not disturb the caller when the send fails', function () {
    $request = requestFor();
    PortSetting::query()->where('setting_key', 'solver_version')->delete();

    submitTrigger(Part2Trigger::newRequest([$request->id]));

    expect(Part2HeldTrigger::query()->count())->toBe(1)->and(SolverRun::query()->count())->toBe(0);
});

it('sends a trigger whose send failed with the next ai:send-held-triggers', function () {
    $request = requestFor();
    PortSetting::query()->where('setting_key', 'solver_version')->delete();
    submitTrigger(Part2Trigger::newRequest([$request->id]));
    PortSetting::query()->create(['setting_key' => 'solver_version', 'setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);

    $this->artisan('ai:send-held-triggers')->expectsOutputToContain('was sent.')->assertSuccessful();
    $this->artisan('ai:send-held-triggers')->expectsOutputToContain('No solve was sent.')->assertSuccessful();

    expect(solvesSent())->toHaveCount(1)
        ->and(solvesSent()[0]['triggers'][0]['berthing_request_ids'])->toBe([$request->id])
        ->and(Part2HeldTrigger::query()->count())->toBe(0);
});

it('schedules ai:send-held-triggers every thirty seconds without overlapping', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'ai:send-held-triggers'));

    expect($event)->not->toBeNull()
        ->and($event->repeatSeconds)->toBe(30)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});

it('refuses a trigger outside a transaction', function () {
    DB::rollBack();

    try {
        expect(fn () => app(Part2TriggerInbox::class)->submit(Part2Trigger::newRequest([1])))->toThrow(LogicException::class);
    } finally {
        DB::beginTransaction();
    }
});
