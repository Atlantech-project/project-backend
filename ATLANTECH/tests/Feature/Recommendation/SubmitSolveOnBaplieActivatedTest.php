<?php

use App\Modules\AiBridge\Completion\CompletionRouter;
use App\Modules\AiBridge\Completion\CompletionValidator;
use App\Modules\AiBridge\Completion\RoutingResult;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\Baplie\Enums\BaplieFileParseStatus;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Events\BaplieParseFinished;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\Part2TriggerInbox;
use App\Modules\Shared\Enums\RunStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * P4-K1 step 4b: a container request that waited for its BAPLIE is solved when the file becomes ACTIVE (CT-10 v1.2, DEC-28).
 * The file is activated through the real BAPLIE_PARSE completion.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->publisher = AiJobPublisher::fake();
    PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
});

afterEach(function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::rollBack();
    DB::disconnect();
});

function requestOfType(string $typeCode, S $status = S::EntryWindowConfirmed): BerthingRequest
{
    $type = VesselType::query()->firstWhere('code', $typeCode) ?? VesselType::factory()->create(['code' => $typeCode]);

    return BerthingRequest::factory()->create([
        'status' => $status,
        'vessel_id' => Vessel::factory()->create(['vessel_type_id' => $type->id])->id,
    ]);
}

function activateBaplie(BerthingRequest $request): RoutingResult
{
    $file = BaplieFile::factory()->create(['berthing_request_id' => $request->id, 'vessel_id' => $request->vessel_id]);
    $file->forceFill(['parse_status' => BaplieFileParseStatus::Parsed])->save();
    $run = BaplieParseRun::factory()->create([
        'baplie_file_id' => $file->id, 'status' => RunStatus::Done, 'outcome' => 'PARSED', 'started_at' => now()->subMinute(), 'finished_at' => now(),
    ]);
    $message = completionJson(
        ['job_type' => 'BAPLIE_PARSE', 'run_id' => $run->id, 'baplie_file_id' => $file->id, 'outcome' => 'PARSED'],
        ['entry_window_proposal_id'],
    );

    $result = app(CompletionRouter::class)->route(app(CompletionValidator::class)->parse($message));

    expect($file->fresh()->status)->toBe(BaplieFileStatus::Active);

    return $result;
}

/**
 * What the confirmation of an entry window does (P4-J3): the status and the trigger in one transaction.
 */
function confirmEntryWindow(BerthingRequest $request): void
{
    DB::transaction(function () use ($request): void {
        DB::table('berthing_requests')->where('id', $request->id)->update(['status' => S::EntryWindowConfirmed->value]);
        app(Part2TriggerInbox::class)->submit(Part2Trigger::newRequest([$request->id]));
    });
}

function expectOneSolveOf(BerthingRequest $request): void
{
    $solves = array_column(test()->publisher->published(AiJobType::Part2Solve), 'payload');

    expect($solves)->toEqual([[
        'trigger_type' => 'NEW_REQUEST',
        'triggers' => [['trigger_type' => 'NEW_REQUEST', 'berthing_request_ids' => [$request->id]]],
    ]])->and(Part2HeldTrigger::query()->count())->toBe(0);
}

it('solves a container request once when the window is confirmed before the BAPLIE', function () {
    $request = requestOfType('CONTAINER', S::CustomsApproved);

    confirmEntryWindow($request);
    $this->publisher->assertNothingPublished();

    activateBaplie($request);
    expectOneSolveOf($request);
});

it('solves a container request once when the BAPLIE comes before the window', function () {
    $request = requestOfType('CONTAINER', S::CustomsApproved);

    activateBaplie($request);
    $this->publisher->assertNothingPublished();

    confirmEntryWindow($request);
    expectOneSolveOf($request);
});

it('submits only for a request that waits for its first recommendation', function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');

    foreach (S::cases() as $status) {
        activateBaplie(requestOfType('CONTAINER', $status));

        expect(SolverRun::query()->count())->toBe($status === S::EntryWindowConfirmed ? 1 : 0, $status->value)
            ->and(Part2HeldTrigger::query()->count())->toBe(0);

        SolverRun::query()->delete();
    }
});

it('does not submit for a vessel that is not a container vessel', function () {
    activateBaplie(requestOfType('BULK_CARRIER'));

    $this->publisher->assertNothingPublished();
    expect(Part2HeldTrigger::query()->count())->toBe(0);
});

it('holds the trigger while another solve is active', function () {
    confirmEntryWindow(requestOfType('BULK_CARRIER'));
    $request = requestOfType('CONTAINER');

    activateBaplie($request);

    expect(SolverRun::query()->count())->toBe(1)
        ->and(Part2HeldTrigger::query()->sole()->berthing_request_ids)->toBe([$request->id]);
});

it('does not disturb the BAPLIE completion when the trigger cannot be stored', function () {
    $finished = 0;
    Event::listen(BaplieParseFinished::class, function () use (&$finished): void {
        $finished++;
    });
    $this->mock(Part2TriggerInbox::class)->shouldReceive('submit')->once()->andThrow(new RuntimeException('the database is away'));

    expect(activateBaplie(requestOfType('CONTAINER')))->toBe(RoutingResult::Handled)->and($finished)->toBe(1);
});
