<?php

namespace App\Modules\Recommendation\Listeners;

use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SsePublisher;
use App\Modules\Recommendation\Events\Part2RequestResolved;

/**
 * The end of a Part 2 solve for one request, to port staff (CT-05 §5, `contracts/realtime-sse.md:61,72`):
 * `RECOMMENDATION_READY` with the status of the request, or `RUN_FAILED` with `run_type` PART2. An `error_category` of null
 * means that the solve worked and found no feasible plan (P4-K1 Q4).
 */
class PublishPart2Result
{
    public function __construct(private readonly SsePublisher $publisher) {}

    public function handle(Part2RequestResolved $event): void
    {
        $request = BerthingRequest::query()->find($event->berthingRequestId, ['id', 'status', 'requested_terminal_id']);

        if ($request === null) {
            return;
        }

        [$type, $extra] = $event->recommendationId !== null
            ? [SseEventType::RecommendationReady, ['recommendation_id' => $event->recommendationId, 'status' => $request->status->value]]
            : [SseEventType::RunFailed, ['run_type' => 'PART2', 'error_category' => $event->errorCategory]];

        $this->publisher->publish(SseEvent::forType($type, 'berthing_request', $request->id, $extra, $request->requested_terminal_id));
    }
}
