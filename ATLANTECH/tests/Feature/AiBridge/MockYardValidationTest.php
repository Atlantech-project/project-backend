<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\CompletionSender;
use App\Modules\AiBridge\Mock\MockWorker;
use App\Modules\AiBridge\Mock\MockWorkResult;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Testing\FakeAiJobPublisher;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Yard\Models\TerminalRecommendation;
use App\Modules\Yard\Services\YardRunQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * P3-I6: the yard mock (`queue:yard`, CT-19 §3, CT-11) and the validation mock (`queue:validate`, CT-13). Foreign keys are
 * off, as in RunQueuesTest, so each test builds only the rows the mock reads.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    AiJobPublisher::fake();
    $this->completions = CompletionSender::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
});

afterEach(function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::rollBack();
    DB::disconnect();
});

/**
 * A yard recommendation of a request with an ACTIVE BAPLIE of `$containers` containers and `$slots` free slots, with its
 * yard run queued and played.
 *
 * @return array{0: TerminalRecommendation, 1: int, 2: MockWorkResult}
 */
function playYard(string $vesselName = 'MSC Aurora', int $containers = 2, int $slots = 3): array
{
    $terminalId = 7;
    $vessel = Vessel::factory()->create(['name' => $vesselName]);
    $request = BerthingRequest::factory()->create(['vessel_id' => $vessel->id]);
    $recommendation = Recommendation::factory()->create(['berthing_request_id' => $request->id, 'terminal_id' => $terminalId]);
    $yard = TerminalRecommendation::factory()->create(['recommendation_id' => $recommendation->id, 'terminal_id' => $terminalId]);

    $file = BaplieFile::factory()->create(['vessel_id' => $vessel->id, 'berthing_request_id' => $request->id, 'status' => 'ACTIVE']);

    for ($line = 1; $line <= $containers; $line++) {
        DB::table('container_manifest_entries')->insert(['baplie_file_id' => $file->id, 'container_id' => $line, 'stowage_bay' => $line]);
    }

    $facility = DB::table('storage_facilities')->insertGetId(['terminal_id' => $terminalId, 'terminal_type' => 'CONTAINER', 'storage_type_id' => 1, 'detail_kind' => 'CONTAINER_YARD', 'name' => 'Yard', 'code' => 'Y'.$yard->id]);
    $zone = DB::table('yard_zones')->insertGetId(['container_yard_id' => $facility, 'detail_kind' => 'CONTAINER_YARD', 'yard_zone_type_id' => 1, 'zone_detail' => 'NONE', 'code' => 'Z1']);
    $block = DB::table('yard_blocks')->insertGetId(['yard_zone_id' => $zone, 'code' => 'B1']);

    for ($slot = 1; $slot <= $slots; $slot++) {
        DB::table('yard_slots')->insert(['yard_block_id' => $block, 'bay' => $slot, 'row_no' => 1, 'tier' => 1, 'status' => 'ACTIVE']);
    }

    $run = DB::transaction(fn () => app(YardRunQueue::class)->queue($yard, 311, test()->staff));
    /** @var FakeAiJobPublisher $publisher */
    $publisher = app(AiJobPublisher::class);
    $message = collect($publisher->published(AiJobType::YardPlacement))->last();

    return [$yard->fresh(), $run->id, app(MockWorker::class)->process('queue:yard', json_encode($message))];
}

it('plays YARD_REC_GENERATED: one item per container in the free slots, confidence 1 and a DONE run', function () {
    [$yard, $runId, $result] = playYard();

    $items = DB::table('yard_placement_items')->where('terminal_recommendation_id', $yard->id)->get();
    $run = DB::table('yard_runs')->where('id', $runId)->first();

    expect($result)->toBe(MockWorkResult::Sent)
        ->and($items)->toHaveCount(2)
        ->and($items->pluck('yard_slot_id')->unique())->toHaveCount(2)
        ->and($items->every(fn (object $item): bool => $item->rec_type === 'YARD_PLACEMENT'))->toBeTrue()
        ->and(DB::table('terminal_recommendations')->where('id', $yard->id)->first())->toMatchArray(['lifecycle_status' => 'YARD_REC_GENERATED', 'confidence' => '1.000', 'failure_reason' => null])
        ->and($run)->toMatchArray(['status' => 'DONE', 'outcome' => 'YARD_REC_GENERATED', 'error_category' => null])
        ->and($this->completions->sent()[0])->toMatchArray(['job_type' => 'YARD_PLACEMENT', 'run_id' => $runId, 'status' => 'DONE', 'outcome' => 'YARD_REC_GENERATED', 'terminal_recommendation_id' => $yard->id]);
});

it('places only what fits: partial placement is still YARD_REC_GENERATED with a lower confidence', function () {
    [$yard] = playYard(containers: 4, slots: 3);

    expect(DB::table('yard_placement_items')->where('terminal_recommendation_id', $yard->id)->count())->toBe(3)
        ->and(DB::table('terminal_recommendations')->where('id', $yard->id)->value('confidence'))->toBe('0.750');
});

it('plays GENERATION_FAILED / INFEASIBLE with a failure reason and no items', function () {
    [$yard, $runId] = playYard('MSC Aurora [MOCK:GENERATION_FAILED]');

    $row = DB::table('terminal_recommendations')->where('id', $yard->id)->first();

    expect(DB::table('yard_runs')->where('id', $runId)->first())->toMatchArray(['status' => 'FAILED', 'outcome' => 'GENERATION_FAILED', 'error_category' => 'INFEASIBLE'])
        ->and($row->lifecycle_status)->toBe('GENERATION_FAILED')
        ->and($row->failure_reason)->toStartWith('INFEASIBLE: ')
        ->and($row->confidence)->toBeNull()
        ->and(DB::table('yard_placement_items')->count())->toBe(0)
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'FAILED', 'outcome' => 'GENERATION_FAILED', 'error_category' => 'INFEASIBLE', 'terminal_recommendation_id' => $yard->id]);
});

it('fails INFEASIBLE when no container can be placed', function () {
    [, , $result] = playYard(slots: 0);

    expect($result)->toBe(MockWorkResult::Sent)
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'FAILED', 'outcome' => 'GENERATION_FAILED', 'error_category' => 'INFEASIBLE']);
});

it('rolls back and sends nothing when the row is no longer YARD_REC_REQUESTED', function () {
    $vessel = Vessel::factory()->create();
    $request = BerthingRequest::factory()->create(['vessel_id' => $vessel->id]);
    $recommendation = Recommendation::factory()->create(['berthing_request_id' => $request->id]);
    $yard = TerminalRecommendation::factory()->create(['recommendation_id' => $recommendation->id]);
    $run = DB::transaction(fn () => app(YardRunQueue::class)->queue($yard, 311, $this->staff));
    DB::table('terminal_recommendations')->where('id', $yard->id)->update(['lifecycle_status' => 'YARD_REC_ACCEPTED']);
    $message = collect(app(AiJobPublisher::class)->published(AiJobType::YardPlacement))->last();

    expect(app(MockWorker::class)->process('queue:yard', json_encode($message)))->toBe(MockWorkResult::Abandoned);

    $this->completions->assertNothingSent();
    expect(DB::table('yard_placement_items')->count())->toBe(0);
});

it('finishes an invalid yard message FAILED / INVALID_ENVELOPE with the recommendation id read from the run', function () {
    [$yard, $runId] = playYard();
    $queued = DB::transaction(fn () => app(YardRunQueue::class)->queue($yard->fresh(), 312, $this->staff));
    $message = collect(app(AiJobPublisher::class)->published(AiJobType::YardPlacement))->last();
    unset($message['payload']['operational_plan_id']);

    expect(app(MockWorker::class)->process('queue:yard', json_encode($message)))->toBe(MockWorkResult::Sent);

    expect($this->completions->sent()[1])->toMatchArray(['status' => 'FAILED', 'error_category' => 'INVALID_ENVELOPE', 'terminal_recommendation_id' => $yard->id]);
});

/**
 * @param  array<string, mixed>  $payload
 */
function playValidation(string $vesselName, string $type = 'OVERRIDE', array $payload = []): MockWorkResult
{
    $vessel = Vessel::factory()->create(['name' => $vesselName]);
    $request = BerthingRequest::factory()->create(['vessel_id' => $vessel->id]);
    $recommendation = Recommendation::factory()->create(['berthing_request_id' => $request->id]);
    $subject = $type === 'YARD_ADJUSTMENT'
        ? TerminalRecommendation::factory()->create(['recommendation_id' => $recommendation->id])->id
        : $recommendation->id;

    $message = [
        'contract_version' => '1.0',
        'job_type' => 'VALIDATION',
        'job_id' => (string) Str::uuid(),
        'run_id' => null,
        'enqueued_at' => '2026-12-09T10:00:00Z',
        'triggered_by_user_id' => test()->staff->id,
        'payload' => [
            'validation_type' => $type,
            'subject_id' => $subject,
            'proposed_change' => $type === 'YARD_ADJUSTMENT'
                ? ['placements' => [['manifest_entry_id' => 5, 'yard_block_id' => 1, 'yard_slot_id' => null]]]
                : ['changes' => [['component_type' => 'BERTH', 'override_berth_id' => 1]]],
            ...$payload,
        ],
    ];

    return app(MockWorker::class)->process('queue:validate', json_encode($message));
}

it('answers VALID with no rows and a validation result', function () {
    $rows = DB::table('audit_logs')->count();

    expect(playValidation('MSC Aurora'))->toBe(MockWorkResult::Sent);

    $sent = $this->completions->sent()[0];

    expect($sent)->toMatchArray(['job_type' => 'VALIDATION', 'run_id' => null, 'status' => 'DONE', 'outcome' => 'VALID', 'error_category' => null])
        ->and($sent['validation_result'])->toMatchArray(['validation_type' => 'OVERRIDE', 'valid' => true, 'violations' => []])
        ->and(DB::table('audit_logs')->count())->toBe($rows);
});

it('answers VIOLATIONS for an override with a hard safety violation', function () {
    playValidation('MSC Aurora [MOCK:VIOLATIONS]');

    $result = $this->completions->sent()[0]['validation_result'];

    expect($this->completions->sent()[0]['outcome'])->toBe('VIOLATIONS')
        ->and($result['valid'])->toBeFalse()
        ->and($result['violations'][0])->toMatchArray(['kind' => 'SAFETY', 'constraint_type_code' => 'MIN_UKC_M', 'is_hard_safety_limit' => true]);
});

it('answers VIOLATIONS for a yard adjustment with a structural violation naming the container', function () {
    playValidation('MSC Aurora [MOCK:VIOLATIONS]', 'YARD_ADJUSTMENT');

    expect($this->completions->sent()[0]['validation_result']['violations'][0])
        ->toMatchArray(['kind' => 'STRUCTURAL', 'constraint_type_code' => 'YARD_SLOT_OCCUPIED', 'is_hard_safety_limit' => false, 'manifest_entry_id' => 5]);
});

it('sends nothing for NO_RESPONSE', function () {
    expect(playValidation('MSC Aurora [MOCK:NO_RESPONSE]'))->toBe(MockWorkResult::NoResponse);

    $this->completions->assertNothingSent();
});
