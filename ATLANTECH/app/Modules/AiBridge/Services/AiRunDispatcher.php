<?php

namespace App\Modules\AiBridge\Services;

use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Messages\AiJob;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\AiBridge\Publishing\AiJobPublisher;
use App\Modules\AiBridge\Publishing\InvalidAiEnvelope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * "Run row first" (CT-08 §5 rule 1): stores the job of a QUEUED run in the outbox inside the caller's transaction, and
 * pushes it only after that transaction commits. The only caller of `AiJobPublisher::publish()` for jobs with a run row.
 */
class AiRunDispatcher
{
    public function __construct(private readonly AiJobPublisher $publisher) {}

    /**
     * Call it in the transaction that inserted the run row. A rollback leaves no dispatch and sends nothing.
     *
     * @throws LogicException Without an open transaction, or for a job without a run row (VALIDATION).
     */
    public function queue(AiJob $job): AiJobDispatch
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A job is queued in the same transaction as its run row.');
        }

        $jobType = RunJobType::fromJobType($job->jobType);

        if ($jobType === null || $job->runId === null) {
            throw new LogicException("A {$job->jobType->value} job has no run row to queue.");
        }

        $dispatch = new AiJobDispatch([
            'job_type' => $jobType,
            'run_id' => $job->runId,
            'triggered_by_user_id' => $job->triggeredByUserId,
            'payload' => $job->payload,
        ]);
        $dispatch->created_at = now();
        $dispatch->save();

        DB::afterCommit(fn (): bool => $this->send($dispatch->id));

        return $dispatch;
    }

    /**
     * Push the stored job. Never throws: the change that queued the run is already committed, so a failure is recorded on
     * the dispatch and the sweeper sends it again. A message that fails validation is never sent and never retried (Q3).
     *
     * @return bool Whether a message reached Redis.
     */
    public function send(int $dispatchId): bool
    {
        try {
            $dispatch = AiJobDispatch::query()->find($dispatchId);

            if ($dispatch === null || $dispatch->abandoned_at !== null) {
                return false;
            }

            try {
                $published = $this->publisher->publish(new AiJob(
                    $dispatch->job_type->jobType(),
                    $dispatch->run_id,
                    $dispatch->triggered_by_user_id,
                    $dispatch->payload,
                ));
            } catch (InvalidAiEnvelope $exception) {
                Log::critical('An AI job failed envelope validation and will never be sent.', $this->context($dispatch, $exception));
                $dispatch->forceFill(['abandoned_at' => now(), 'last_error' => $this->errorText($exception)])->save();

                return false;
            } catch (Throwable $exception) {
                Log::warning('An AI job could not be pushed; the sweeper will send it again.', $this->context($dispatch, $exception));
                $dispatch->forceFill(['last_error' => $this->errorText($exception)])->save();

                return false;
            }

            $dispatch->forceFill([
                'last_job_id' => $published->jobId,
                'last_envelope' => $published->message,
                'send_count' => $dispatch->send_count + 1,
                'last_sent_at' => now(),
                'last_error' => null,
            ])->save();

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function context(AiJobDispatch $dispatch, Throwable $exception): array
    {
        return [
            'dispatch_id' => $dispatch->id,
            'job_type' => $dispatch->job_type->value,
            'run_id' => $dispatch->run_id,
            'error' => $exception->getMessage(),
        ];
    }

    private function errorText(Throwable $exception): string
    {
        return Str::limit($exception->getMessage(), 497);
    }
}
