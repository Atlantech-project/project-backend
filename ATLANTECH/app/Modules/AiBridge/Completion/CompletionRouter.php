<?php

namespace App\Modules\AiBridge\Completion;

use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Events\AiResultHandled;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Handles one completion exactly once (CT-14): claim, then the handler of its job type, then the events, in one
 * transaction. A run is claimed with `result_handled_at`; VALIDATION and PART3_EVALUATION, which have no run row, with a
 * Redis key on `job_id`. The consumer and the poller both come here, so whichever is first wins and the other is skipped.
 */
class CompletionRouter
{
    /**
     * A run in one of these is not finished: a C-06 for it is early or stale, and the poller leaves it alone.
     */
    public const array UNFINISHED_STATUSES = ['QUEUED', 'RUNNING', 'REPLACED'];

    private const int DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private readonly CompletionHandlers $handlers,
        private readonly AuditService $audit,
    ) {}

    public function route(CompletionMessage $completion): RoutingResult
    {
        $runType = $completion->jobType->runJobType();

        if ($runType === null && ! $this->reserve($completion)) {
            Log::info('A duplicate AI completion was ignored.', $completion->logContext());

            return RoutingResult::Skipped;
        }

        try {
            return DB::transaction(fn (): RoutingResult => $this->handle($completion, $runType), self::DEADLOCK_ATTEMPTS);
        } catch (Throwable $exception) {
            $this->release($completion, $runType);
            Log::error('An AI completion could not be handled; it is tried again later.', $completion->logContext() + [
                'error' => $exception->getMessage(),
            ]);

            return RoutingResult::Failed;
        }
    }

    private function handle(CompletionMessage $completion, ?RunJobType $runType): RoutingResult
    {
        $outcome = null;

        if ($runType !== null) {
            $outcome = $this->claim($runType, $completion);

            if ($outcome === null) {
                return RoutingResult::Skipped;
            }
        }

        $handler = $this->handlers->for($completion->jobType);

        if ($handler === null) {
            Log::notice('No handler is registered for this AI completion yet; it is marked as handled.', $completion->logContext());
        } else {
            $handler->handle($completion, $outcome);
        }

        event(new AiResultHandled(
            $completion->jobType,
            $completion->runId,
            $completion->jobId,
            $completion->source,
            $outcome?->runStatus,
            $outcome?->outcome ?? $completion->field('outcome'),
        ));

        if ($runType !== null && $outcome->failed()) {
            event(new AiRunFailed($runType, $completion->runId, $outcome->errorCategory, $completion->source));
        }

        return RoutingResult::Handled;
    }

    /**
     * @return RunOutcome|null Null when the run is unknown, not finished or already handled.
     */
    private function claim(RunJobType $runType, CompletionMessage $completion): ?RunOutcome
    {
        $table = $runType->runTable();
        $handledAt = now();

        $claimed = DB::table($table)
            ->where('id', $completion->runId)
            ->whereNull('result_handled_at')
            ->whereNotIn('status', self::UNFINISHED_STATUSES)
            ->update(['result_handled_at' => $handledAt]);

        $row = DB::table($table)->where('id', $completion->runId)->first();

        if ($claimed !== 1) {
            Log::info('An AI completion was not claimed: the run is unknown, not finished or already handled.', $completion->logContext() + [
                'status' => $row?->status,
                'result_handled_at' => $row?->result_handled_at,
            ]);

            return null;
        }

        $this->audit->record(AuditLogAction::Update, $table, $completion->runId, null,
            ['result_handled_at' => null],
            [
                'result_handled_at' => $handledAt->format('Y-m-d H:i:s'),
                'source' => $completion->source->value,
                'job_id' => $completion->jobId,
            ],
        );

        return RunOutcome::of($runType, $row, $completion);
    }

    private function reserve(CompletionMessage $completion): bool
    {
        if ($completion->jobId === null) {
            return true;
        }

        return (bool) Redis::connection('ai')->set(
            $this->dedupeKey($completion->jobId), 1, 'EX', (int) config('ai.completion_dedupe_ttl_seconds'), 'NX',
        );
    }

    private function release(CompletionMessage $completion, ?RunJobType $runType): void
    {
        if ($runType !== null || $completion->jobId === null) {
            return;
        }

        try {
            Redis::connection('ai')->del($this->dedupeKey($completion->jobId));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function dedupeKey(string $jobId): string
    {
        return "ai:handled:{$jobId}";
    }
}
