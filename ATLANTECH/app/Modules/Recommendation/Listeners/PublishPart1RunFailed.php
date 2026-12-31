<?php

namespace App\Modules\Recommendation\Listeners;

use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SsePublisher;
use App\Modules\Recommendation\Models\Part1Run;

/**
 * `RUN_FAILED` with `run_type` PART1 to port staff, for a Part 1 run its worker failed or the stale sweep timed out
 * (CT-05 §5, `contracts/realtime-sse.md:72`). PART2 is `PublishPart2Result`, one event per request of the solve.
 */
class PublishPart1RunFailed
{
    public function __construct(private readonly SsePublisher $publisher) {}

    public function handle(AiRunFailed $event): void
    {
        if ($event->runType !== RunJobType::Part1Run) {
            return;
        }

        $request = Part1Run::query()
            ->join('berthing_requests', 'berthing_requests.id', '=', 'part1_runs.berthing_request_id')
            ->where('part1_runs.id', $event->runId)
            ->first(['berthing_requests.id', 'berthing_requests.requested_terminal_id']);

        if ($request === null) {
            return;
        }

        $this->publisher->publish(SseEvent::forType(
            SseEventType::RunFailed,
            'berthing_request',
            (int) $request->id,
            ['run_type' => 'PART1', 'error_category' => $event->errorCategory],
            (int) $request->requested_terminal_id,
        ));
    }
}
