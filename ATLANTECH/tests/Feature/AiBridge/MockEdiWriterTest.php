<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\CompletionSender;
use App\Modules\AiBridge\Mock\MockWorker;
use App\Modules\AiBridge\Mock\MockWorkResult;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Testing\FakeAiJobPublisher;
use App\Modules\Baplie\Enums\BaplieParseRunSource;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Services\BaplieParseQueue;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\ContainerSizeType;
use App\Modules\MasterData\Models\Vessel;
use Illuminate\Support\Facades\DB;

/*
 * P3-I6: the EDI mock (`queue:edi`, CT-19 §3, CT-12): manifest rows or parse issues, `parse_status`, and a parse run that
 * ends DONE or FAILED. The mock never writes `baplie_files.status`.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    AiJobPublisher::fake();
    $this->completions = CompletionSender::fake();
    $this->staff = makeUserWithRole(Role::PortStaff);
    ContainerSizeType::factory()->create();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * Queues a parse of a new STAGED file of the vessel and plays it.
 *
 * @return array{0: BaplieFile, 1: int, 2: MockWorkResult}
 */
function playEdi(string $vesselName = 'MSC Aurora'): array
{
    $vessel = Vessel::factory()->create(['name' => $vesselName]);
    $request = BerthingRequest::factory()->create(['vessel_id' => $vessel->id]);
    $file = BaplieFile::factory()->create(['vessel_id' => $vessel->id, 'berthing_request_id' => $request->id]);
    $run = DB::transaction(fn () => app(BaplieParseQueue::class)->queue($file, BaplieParseRunSource::File, test()->staff));
    /** @var FakeAiJobPublisher $publisher */
    $publisher = app(AiJobPublisher::class);
    $message = collect($publisher->published(AiJobType::BaplieParse))->last();

    return [$file, $run->id, app(MockWorker::class)->process('queue:edi', json_encode($message))];
}

function parseRunRow(int $id): object
{
    return DB::table('baplie_parse_runs')->where('id', $id)->first();
}

it('plays PARSED with a manifest, PARSED status and a DONE run, and leaves the file STAGED', function () {
    [$file, $runId, $result] = playEdi();

    $run = parseRunRow($runId);
    $entries = DB::table('container_manifest_entries')->where('baplie_file_id', $file->id)->get();

    expect($result)->toBe(MockWorkResult::Sent)
        ->and($run)->toMatchArray(['status' => 'DONE', 'outcome' => 'PARSED', 'error_category' => null, 'container_count' => 3, 'worker_version' => CompletionSender::WORKER_VERSION])
        ->and($entries)->toHaveCount(3)
        ->and($entries->every(fn (object $entry): bool => $entry->full_empty === 'FULL' && $entry->port_of_discharge !== null))->toBeTrue()
        ->and(DB::table('containers')->count())->toBe(3)
        ->and(DB::table('baplie_files')->where('id', $file->id)->first())->toMatchArray(['parse_status' => 'PARSED', 'status' => 'STAGED'])
        ->and($this->completions->sent()[0])->toMatchArray(['job_type' => 'BAPLIE_PARSE', 'run_id' => $runId, 'status' => 'DONE', 'outcome' => 'PARSED', 'baplie_file_id' => $file->id]);
});

it('gives a file the same containers every time and does not duplicate them', function () {
    [$file] = playEdi();
    $numbers = DB::table('containers')->orderBy('container_number')->pluck('container_number')->all();

    expect($numbers)->toHaveCount(3)
        ->and(collect($numbers)->every(fn (string $number): bool => preg_match('/\AMCKU\d{7}\z/', $number) === 1))->toBeTrue();

    $run = DB::transaction(fn () => app(BaplieParseQueue::class)->queue($file, BaplieParseRunSource::File, $this->staff));
    $message = collect(app(AiJobPublisher::class)->published(AiJobType::BaplieParse))->last();
    app(MockWorker::class)->process('queue:edi', json_encode($message));

    expect(DB::table('containers')->count())->toBe(3)
        ->and(DB::table('container_manifest_entries')->where('baplie_file_id', $file->id)->count())->toBe(3)
        ->and(parseRunRow($run->id)->status)->toBe('DONE');
});

it('plays QUARANTINED with an ERROR issue, the staged payload and no manifest', function () {
    [$file, $runId] = playEdi('MSC Aurora [MOCK:QUARANTINED]');

    $row = DB::table('baplie_files')->where('id', $file->id)->first();

    expect(parseRunRow($runId))->toMatchArray(['status' => 'DONE', 'outcome' => 'QUARANTINED'])
        ->and($row->parse_status)->toBe('QUARANTINED')
        ->and(json_decode($row->staged_payload, true)['format_version'])->toBe('1.0')
        ->and(DB::table('baplie_parse_issues')->where('baplie_file_id', $file->id)->where('severity', 'ERROR')->count())->toBe(1)
        ->and(DB::table('container_manifest_entries')->count())->toBe(0)
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'DONE', 'outcome' => 'QUARANTINED']);
});

it('plays REJECTED with an ERROR issue on UNH and parse_status FAILED', function () {
    [$file, $runId] = playEdi('MSC Aurora [MOCK:REJECTED]');

    $issue = DB::table('baplie_parse_issues')->where('baplie_file_id', $file->id)->sole();

    expect(parseRunRow($runId))->toMatchArray(['status' => 'DONE', 'outcome' => 'REJECTED'])
        ->and($issue)->toMatchArray(['severity' => 'ERROR', 'segment_ref' => 'UNH'])
        ->and(DB::table('baplie_files')->where('id', $file->id)->value('parse_status'))->toBe('FAILED')
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'DONE', 'outcome' => 'REJECTED']);
});

it('plays FAILED with a failed run, INTERNAL_ERROR and a failure reason', function () {
    [$file, $runId] = playEdi('MSC Aurora [MOCK:FAILED]');

    $run = parseRunRow($runId);

    expect($run)->toMatchArray(['status' => 'FAILED', 'outcome' => null, 'error_category' => 'INTERNAL_ERROR'])
        ->and(json_decode($run->result_detail, true)['failure_reason']['error_category'])->toBe('INTERNAL_ERROR')
        ->and(DB::table('baplie_files')->where('id', $file->id)->value('parse_status'))->toBe('FAILED')
        ->and($this->completions->sent()[0])->toMatchArray(['status' => 'FAILED', 'outcome' => null, 'error_category' => 'INTERNAL_ERROR', 'baplie_file_id' => $file->id]);
});

it('never makes the file ACTIVE: that is the Backend on C-06 (DEC-08)', function () {
    [$file] = playEdi();

    expect(DB::table('baplie_files')->where('id', $file->id)->value('status'))->toBe('STAGED');
});
