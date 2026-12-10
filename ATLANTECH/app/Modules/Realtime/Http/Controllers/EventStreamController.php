<?php

namespace App\Modules\Realtime\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Realtime\Contracts\SseViewerResolver;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SseEventStore;
use App\Modules\Realtime\Sse\SseViewer;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * `GET /api/v1/events` (CT-05, DEC-05): the dashboard's live update stream. Refusals happen in the `port.api` chain before
 * the stream opens. The stream replays what the client missed, then sends new events this viewer may see, pings when idle,
 * reads the viewer again every `recheck_seconds`, and ends after `max_connection_seconds`; the browser reconnects.
 */
class EventStreamController extends Controller
{
    public function __construct(
        private readonly SseEventStore $store,
        private readonly SseViewerResolver $viewers,
    ) {}

    /**
     * @throws ApiProblemException 403 FORBIDDEN when the user has no viewer (no active role with `events.read`).
     */
    public function __invoke(Request $request): StreamedResponse
    {
        $viewer = $this->viewers->resolve((int) $request->user()->getAuthIdentifier());

        if ($viewer === null) {
            throw new ApiProblemException(ErrorCode::Forbidden);
        }

        $lastEventId = $request->header('Last-Event-ID');

        return response()->stream(fn () => $this->stream($viewer, $lastEventId), 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function stream(SseViewer $viewer, ?string $lastEventId): void
    {
        $maxSeconds = (int) config('realtime.max_connection_seconds');

        if (! app()->runningInConsole()) {
            set_time_limit($maxSeconds + 30);
        }

        $now = microtime(true);
        $deadline = $now + $maxSeconds;
        $nextPing = $now + config('realtime.ping_seconds');
        $nextRecheck = $now + config('realtime.recheck_seconds');

        try {
            $this->write('retry: '.config('realtime.retry_ms')."\n\n");
            $cursor = $this->catchUp($viewer, $lastEventId);

            while (! connection_aborted()) {
                $now = microtime(true);

                if ($now >= $deadline) {
                    return;
                }

                if ($now >= $nextRecheck) {
                    $fresh = $this->viewers->resolve($viewer->userId);

                    if ($fresh === null || ! $fresh->sameScopeAs($viewer)) {
                        return;
                    }

                    $nextRecheck = $now + config('realtime.recheck_seconds');
                }

                if ($now >= $nextPing) {
                    $this->write(": ping\n\n");
                    $nextPing = $now + config('realtime.ping_seconds');
                }

                $waitMs = (int) ceil((min($deadline, $nextPing, $nextRecheck) - microtime(true)) * 1000);

                foreach ($this->store->wait($cursor, min($waitMs, (int) config('realtime.block_ms'))) as $entry) {
                    $cursor = $entry->id;

                    if ($entry->audience->allows($viewer)) {
                        $this->write($entry->toSse());
                        $nextPing = microtime(true) + config('realtime.ping_seconds');
                    }
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Sends what the client missed and returns the id to read on from. With no `Last-Event-ID` it starts at the newest
     * event; with one the store cannot replay, it sends `RESYNC` (CT-05 §3).
     */
    private function catchUp(SseViewer $viewer, ?string $lastEventId): string
    {
        if ($lastEventId === null || $lastEventId === '') {
            return $this->store->lastId();
        }

        $missed = $this->store->replayAfter($lastEventId);

        if ($missed === null) {
            $cursor = $this->store->lastId();
            $this->writeResync($cursor);

            return $cursor;
        }

        $cursor = $lastEventId;

        foreach ($missed as $entry) {
            $cursor = $entry->id;

            if ($entry->audience->allows($viewer)) {
                $this->write($entry->toSse());
            }
        }

        return $cursor;
    }

    private function writeResync(string $cursor): void
    {
        $data = json_encode(['at' => SseEvent::formatTime(CarbonImmutable::now('UTC'))], JSON_THROW_ON_ERROR);
        $id = $cursor === '0-0' ? '' : "id: {$cursor}\n";

        $this->write($id.'event: '.SseEventType::Resync->value."\ndata: {$data}\n\n");
    }

    private function write(string $text): void
    {
        echo $text;

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}
