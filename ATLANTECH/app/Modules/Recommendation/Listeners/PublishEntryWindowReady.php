<?php

namespace App\Modules\Recommendation\Listeners;

use App\Modules\AiBridge\Enums\CompletionJobType;
use App\Modules\AiBridge\Events\AiResultHandled;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SsePublisher;
use App\Modules\Recommendation\Models\Part1Run;

/**
 * `ENTRY_WINDOW_READY` to port staff when a Part 1 run finishes with an outcome (CT-05 §5, `contracts/realtime-sse.md:60`,
 * FR-EW-02, Q7). It runs after the completion's commit, so it reads what the Part 1 handler (P4-J2) left. A failed run is
 * `RUN_FAILED` instead.
 */
class PublishEntryWindowReady
{
    public function __construct(private readonly SsePublisher $publisher) {}

    public function handle(AiResultHandled $event): void
    {
        if ($event->jobType !== CompletionJobType::Part1Run || $event->runId === null || $event->runStatus !== 'DONE') {
            return;
        }

        $run = Part1Run::query()
            ->join('berthing_requests', 'berthing_requests.id', '=', 'part1_runs.berthing_request_id')
            ->where('part1_runs.id', $event->runId)
            ->first(['part1_runs.berthing_request_id', 'part1_runs.outcome', 'part1_runs.entry_window_proposal_id', 'berthing_requests.requested_terminal_id']);

        if ($run === null || $run->outcome === null) {
            return;
        }

        $this->publisher->publish(SseEvent::forType(
            SseEventType::EntryWindowReady,
            'berthing_request',
            (int) $run->berthing_request_id,
            ['outcome' => $run->outcome->value, 'entry_window_proposal_id' => $run->entry_window_proposal_id],
            (int) $run->requested_terminal_id,
        ));
    }
}
