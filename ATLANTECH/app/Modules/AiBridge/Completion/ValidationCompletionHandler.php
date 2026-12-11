<?php

namespace App\Modules\AiBridge\Completion;

/**
 * VALIDATION (CT-13, CT-14): keeps the worker's answer for the sender of the job. The SSE to the officer is added by the
 * sender's task (P3-H6).
 */
class ValidationCompletionHandler implements CompletionHandler
{
    public function __construct(private readonly ValidationResults $results) {}

    public function handle(CompletionMessage $completion, ?RunOutcome $outcome): void
    {
        $this->results->store($completion->jobId, [
            'status' => $completion->field('status'),
            'outcome' => $completion->field('outcome'),
            'error_category' => $completion->field('error_category'),
            'validation_result' => $completion->field('validation_result'),
            'finished_at' => $completion->field('finished_at'),
        ]);
    }
}
