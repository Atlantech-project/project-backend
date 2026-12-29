<?php

namespace App\Modules\AiBridge\Mock;

use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Mock\Writers\MockResultWriter;
use App\Modules\AiBridge\Publishing\EnvelopeValidator;
use App\Modules\AiBridge\Publishing\InvalidAiEnvelope;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * A mock AI worker (CT-19). `process()` takes one message of a queue and follows the worker rules of CT-08 §6: validate,
 * claim the run, write the result in one transaction whose final run update is guarded by RUNNING, then send one C-06
 * after the commit. The rows written and the C-06 are the same a real worker produces, so the Frontend cannot tell them apart.
 */
class MockWorker
{
    /**
     * The writer of each queue (CT-19 §3).
     *
     * @var list<class-string<MockResultWriter>>
     */
    public const WRITERS = [
        Writers\Part1Writer::class,
        Writers\Part2Writer::class,
        Writers\EdiWriter::class,
        Writers\YardWriter::class,
        Writers\ValidationWriter::class,
    ];

    /**
     * @var array<string, MockResultWriter> Keyed by queue.
     */
    private array $writers = [];

    /**
     * @param  iterable<MockResultWriter>  $writers
     */
    public function __construct(
        private readonly EnvelopeValidator $validator,
        private readonly ScenarioResolver $scenarios,
        private readonly CompletionSender $sender,
        private readonly MockConnection $connection,
        iterable $writers,
    ) {
        foreach ($writers as $writer) {
            $this->writers[$writer->jobType()->queue()] = $writer;
        }
    }

    /**
     * @return list<string> The queues this worker can serve.
     */
    public function queues(): array
    {
        return array_keys($this->writers);
    }

    public function process(string $queue, string $raw): MockWorkResult
    {
        $writer = $this->writers[$queue] ?? null;

        if ($writer === null) {
            Log::warning('A mock worker has no writer for this queue; the message is dropped.', ['queue' => $queue]);

            return MockWorkResult::Dropped;
        }

        try {
            $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $object = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Log::warning('A message that is not JSON was dropped.', ['queue' => $queue, 'raw' => mb_substr($raw, 0, 300)]);

            return MockWorkResult::Dropped;
        }

        try {
            $this->validator->validate($object);

            if (($data['job_type'] ?? null) !== $writer->jobType()->value) {
                throw InvalidAiEnvelope::withErrors((string) ($data['job_type'] ?? 'unknown'), ['job_type' => ["Does not match the queue {$queue}."]]);
            }
        } catch (InvalidAiEnvelope $exception) {
            return $this->rejectInvalid($writer, $data, $exception);
        }

        $job = new MockJob($writer->jobType(), $data['job_id'], $data['run_id'], $data['payload']);

        if (! $this->claim($job)) {
            return MockWorkResult::Ignored;
        }

        return $this->finish($writer, $job, fn (): ?MockOutcome => $writer->write(
            $job,
            $this->scenarios->resolve($job->type, $writer->vesselName($job), $writer->scenarios()),
        ));
    }

    /**
     * CT-08 §6 step 4. A job without a run row (VALIDATION) has no claim.
     */
    private function claim(MockJob $job): bool
    {
        $table = RunJobType::fromJobType($job->type)?->runTable();

        if ($table === null) {
            return true;
        }

        $db = $this->connection->for($job->type);

        return $db->table($table)->where('id', $job->runId)->where('status', 'QUEUED')
            ->update(['status' => 'RUNNING', 'started_at' => $db->raw('UTC_TIMESTAMP()')]) === 1;
    }

    /**
     * @param  callable(): ?MockOutcome  $write
     */
    private function finish(MockResultWriter $writer, MockJob $job, callable $write): MockWorkResult
    {
        $db = $this->connection->for($job->type);

        try {
            $outcome = $db->transaction($write);
        } catch (RunNoLongerRunning $exception) {
            Log::info('A mock worker rolled back: '.$exception->getMessage());

            return MockWorkResult::Abandoned;
        } catch (MockRunFailed $exception) {
            Log::info('A mock worker rolled back and fails the run: '.$exception->getMessage());

            return $this->failAfterRollback($writer, $job, $exception->errorCategory);
        } catch (Throwable $exception) {
            report($exception);

            return $this->failAfterRollback($writer, $job, 'INTERNAL_ERROR');
        }

        return $this->send($job, $outcome);
    }

    /**
     * The scenario threw: finish the run as FAILED so it does not wait for the sweeper. If even that fails the run stays
     * RUNNING and the sweeper marks it (DEC-04).
     */
    private function failAfterRollback(MockResultWriter $writer, MockJob $job, string $errorCategory): MockWorkResult
    {
        try {
            $outcome = $this->connection->for($job->type)->transaction(fn (): MockOutcome => $writer->fail($job, $errorCategory));
        } catch (Throwable $exception) {
            report($exception);

            return MockWorkResult::Abandoned;
        }

        return $this->send($job, $outcome);
    }

    private function send(MockJob $job, ?MockOutcome $outcome): MockWorkResult
    {
        if ($outcome === null) {
            return MockWorkResult::NoResponse;
        }

        $this->sender->send($job, $outcome);

        return MockWorkResult::Sent;
    }

    /**
     * CT-08 §6 step 3: answer FAILED / INVALID_ENVELOPE when the run (or, for VALIDATION, the job) can be identified;
     * otherwise log the message and drop it.
     *
     * @param  array<string, mixed>  $data
     */
    private function rejectInvalid(MockResultWriter $writer, array $data, InvalidAiEnvelope $exception): MockWorkResult
    {
        $jobId = $data['job_id'] ?? null;
        $runId = $data['run_id'] ?? null;
        $hasRun = RunJobType::fromJobType($writer->jobType()) !== null;

        $readable = is_string($jobId) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $jobId) === 1
            && (! $hasRun || (is_int($runId) && $runId > 0));

        if (! $readable) {
            Log::warning('An invalid AI message could not be identified and was dropped.', ['error' => $exception->getMessage()]);

            return MockWorkResult::Dropped;
        }

        $job = new MockJob($writer->jobType(), $jobId, $hasRun ? $runId : null, []);

        if (! $this->claim($job)) {
            return MockWorkResult::Ignored;
        }

        return $this->finish($writer, $job, fn (): MockOutcome => $writer->fail($job, 'INVALID_ENVELOPE'));
    }
}
