<?php

use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\CompletionRouter;
use App\Modules\AiBridge\Completion\CompletionValidator;
use App\Modules\AiBridge\Completion\RoutingResult;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\AiBridge\Services\StaleRunSweeper;
use App\Modules\Baplie\Enums\BaplieFileParseStatus;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Enums\BaplieParseRunOutcome;
use App\Modules\Baplie\Events\BaplieFileActivated;
use App\Modules\Baplie\Events\BaplieParseFinished;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/*
 * P3-I3: the BAPLIE_PARSE completion (CT-12 step 5). The worker writes the data and parse_status; the Backend switches
 * the file to ACTIVE and the previous one to REPLACED, and frees a request whose parse the stale sweep failed (Q16).
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->request = BerthingRequest::factory()->create();
    $this->active = BaplieFile::factory()->create([
        'berthing_request_id' => $this->request->id, 'vessel_id' => $this->request->vessel_id,
        'status' => BaplieFileStatus::Active, 'parse_status' => BaplieFileParseStatus::Parsed,
    ]);
    $this->events = [];
    Event::listen([BaplieFileActivated::class, BaplieParseFinished::class, AiRunFailed::class], fn (object $event) => $this->events[] = $event);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A new upload of the request whose parse ended as the worker wrote it.
 *
 * @param  array<string, mixed>  $run
 */
function parsedUpload(BerthingRequest $request, BaplieFileParseStatus $parseStatus, array $run): BaplieParseRun
{
    $file = BaplieFile::factory()->create(['berthing_request_id' => $request->id, 'vessel_id' => $request->vessel_id]);
    $file->forceFill(['parse_status' => $parseStatus])->save();

    return BaplieParseRun::factory()->create($run + ['baplie_file_id' => $file->id, 'started_at' => now()->subMinute(), 'finished_at' => now()]);
}

function routeParse(BaplieParseRun $run, array $fields): RoutingResult
{
    $message = completionJson(['job_type' => 'BAPLIE_PARSE', 'run_id' => $run->id, 'baplie_file_id' => $run->baplie_file_id] + $fields, ['entry_window_proposal_id']);

    return app(CompletionRouter::class)->route(app(CompletionValidator::class)->parse($message));
}

it('makes a parsed file ACTIVE and the previous one REPLACED, audited, in one transaction', function () {
    $run = parsedUpload($this->request, BaplieFileParseStatus::Parsed, ['status' => RunStatus::Done, 'outcome' => 'PARSED']);
    $audits = AuditLog::query()->count();

    expect(routeParse($run, ['outcome' => 'PARSED']))->toBe(RoutingResult::Handled)
        ->and($run->baplieFile->fresh()->status)->toBe(BaplieFileStatus::Active)
        ->and($this->active->fresh()->status)->toBe(BaplieFileStatus::Replaced)
        ->and(AuditLog::query()->count())->toBe($audits + 3)
        ->and(AuditLog::query()->where('entity_type', 'baplie_files')->where('entity_id', $this->active->id)->sole()->after_state['status'])->toBe('REPLACED');

    [$activated, $finished] = $this->events;
    expect($activated)->toBeInstanceOf(BaplieFileActivated::class)
        ->and($activated->baplieFileId)->toBe($run->baplie_file_id)
        ->and($activated->replacedBaplieFileId)->toBe($this->active->id)
        ->and($finished)->toBeInstanceOf(BaplieParseFinished::class)
        ->and($finished->berthingRequestId)->toBe($this->request->id)
        ->and($finished->outcome)->toBe(BaplieParseRunOutcome::Parsed);
});

it('makes the first file of a request ACTIVE', function () {
    $request = BerthingRequest::factory()->create();
    $run = parsedUpload($request, BaplieFileParseStatus::Parsed, ['status' => RunStatus::Done, 'outcome' => 'PARSED']);

    routeParse($run, ['outcome' => 'PARSED']);

    expect($run->baplieFile->fresh()->status)->toBe(BaplieFileStatus::Active)
        ->and($this->events[0]->replacedBaplieFileId)->toBeNull();
});

it('keeps the file STAGED and the previous file ACTIVE on QUARANTINED or REJECTED', function (string $outcome, BaplieFileParseStatus $parseStatus) {
    $run = parsedUpload($this->request, $parseStatus, ['status' => RunStatus::Done, 'outcome' => $outcome]);

    routeParse($run, ['outcome' => $outcome]);

    expect($run->baplieFile->fresh()->status)->toBe(BaplieFileStatus::Staged)
        ->and($this->active->fresh()->status)->toBe(BaplieFileStatus::Active)
        ->and($this->events)->toHaveCount(1)
        ->and($this->events[0]->outcome->value)->toBe($outcome);
})->with([
    ['QUARANTINED', BaplieFileParseStatus::Quarantined],
    ['REJECTED', BaplieFileParseStatus::Failed],
]);

it('leaves a file the worker failed as the worker wrote it, and reports the failure', function () {
    $run = parsedUpload($this->request, BaplieFileParseStatus::Failed, ['status' => RunStatus::Failed, 'error_category' => 'INTERNAL_ERROR']);
    $audits = AuditLog::query()->count();

    routeParse($run, ['status' => 'FAILED', 'outcome' => null, 'error_category' => 'INTERNAL_ERROR']);

    expect($run->baplieFile->fresh()->status)->toBe(BaplieFileStatus::Staged)
        ->and(AuditLog::query()->count())->toBe($audits + 1)
        ->and($this->events)->toHaveCount(1)
        ->and($this->events[0])->toBeInstanceOf(AiRunFailed::class);
});

it('does not activate a file that was withdrawn while it was parsed', function () {
    Log::spy();
    $run = parsedUpload($this->request, BaplieFileParseStatus::Parsed, ['status' => RunStatus::Done, 'outcome' => 'PARSED']);
    $run->baplieFile->update(['status' => BaplieFileStatus::Withdrawn]);

    routeParse($run, ['outcome' => 'PARSED']);

    expect($run->baplieFile->fresh()->status)->toBe(BaplieFileStatus::Withdrawn)
        ->and($this->active->fresh()->status)->toBe(BaplieFileStatus::Active);
    Log::shouldHaveReceived('warning')->once();
});

it('frees the request when the stale sweep failed its parse: PENDING becomes FAILED', function () {
    $run = parsedUpload($this->request, BaplieFileParseStatus::Pending, ['status' => RunStatus::Running, 'started_at' => now()->subSeconds(1801), 'finished_at' => null]);
    config(['ai.run_stale_after_seconds' => 1800]);
    app(StaleRunSweeper::class)->sweep();

    expect(app(CompletionRouter::class)->route(CompletionMessage::forRun(RunJobType::BaplieParse, $run->id)))->toBe(RoutingResult::Handled)
        ->and($run->baplieFile->fresh()->parse_status)->toBe(BaplieFileParseStatus::Failed)
        ->and($run->baplieFile->fresh()->status)->toBe(BaplieFileStatus::Staged)
        ->and(BaplieFile::query()->where('berthing_request_id', $this->request->id)->where('parse_status', BaplieFileParseStatus::Pending)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('entity_type', 'baplie_files')->where('entity_id', $run->baplie_file_id)->sole()->after_state['parse_status'])->toBe('FAILED')
        ->and($this->events[0]->errorCategory)->toBe('TIMEOUT');
});

it('leaves parse_status alone when a newer parse run of the file exists', function () {
    $run = parsedUpload($this->request, BaplieFileParseStatus::Pending, ['status' => RunStatus::Failed, 'error_category' => 'TIMEOUT']);
    BaplieParseRun::factory()->create(['baplie_file_id' => $run->baplie_file_id]);

    app(CompletionRouter::class)->route(CompletionMessage::forRun(RunJobType::BaplieParse, $run->id));

    expect($run->baplieFile->fresh()->parse_status)->toBe(BaplieFileParseStatus::Pending);
});
