<?php

namespace App\Modules\Baplie\Listeners;

use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Events\AiRunFailed;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SsePublisher;

/**
 * `RUN_FAILED` with `run_type` BAPLIE to port staff, for a parse run its worker failed or the stale sweep timed out
 * (CT-05 §5, `contracts/realtime-sse.md:72`). The request comes from the run's file.
 */
class PublishBaplieRunFailed
{
    public function __construct(private readonly SsePublisher $publisher) {}

    public function handle(AiRunFailed $event): void
    {
        if ($event->runType !== RunJobType::BaplieParse) {
            return;
        }

        $request = BaplieParseRun::query()
            ->join('baplie_files', 'baplie_files.id', '=', 'baplie_parse_runs.baplie_file_id')
            ->join('berthing_requests', 'berthing_requests.id', '=', 'baplie_files.berthing_request_id')
            ->where('baplie_parse_runs.id', $event->runId)
            ->first(['berthing_requests.id', 'berthing_requests.requested_terminal_id']);

        if ($request === null) {
            return;
        }

        $this->publisher->publish(SseEvent::forType(
            SseEventType::RunFailed,
            'berthing_request',
            (int) $request->id,
            ['run_type' => 'BAPLIE', 'error_category' => $event->errorCategory],
            (int) $request->requested_terminal_id,
        ));
    }
}
