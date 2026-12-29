<?php

namespace App\Modules\Execution\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Execution\Http\Requests\SyncEventsIndexRequest;
use App\Modules\Execution\Http\Requests\SyncEventsStoreRequest;
use App\Modules\Execution\Http\Resources\SyncEventResource;
use App\Modules\Execution\Models\SyncEventLog;
use App\Modules\Execution\Services\SyncEvents;
use App\Modules\Execution\Services\SyncHistory;
use App\Modules\Shared\Http\Pagination\PageRequest;
use Illuminate\Http\JsonResponse;

/**
 * Mobile sync events (P5-O2, CT-07 sections 1-3 and 5). No 423: both event types are allowed in READ_ONLY.
 */
class SyncEventsController extends Controller
{
    public function __construct(private readonly SyncEvents $events, private readonly SyncHistory $history) {}

    /**
     * POST /api/v1/sync/events: one result per event, in order. A rejected event does not stop the ones after it.
     */
    public function store(SyncEventsStoreRequest $request): JsonResponse
    {
        return response()->json([
            'results' => array_map(fn (array $event): array => $this->events->apply($request->user(), $event), $request->events()),
        ]);
    }

    /**
     * GET /api/v1/sync/events: the caller's own events of a period, newest first.
     */
    public function index(SyncEventsIndexRequest $request): JsonResponse
    {
        $page = PageRequest::fromRequest($request)->paginate(SyncEventLog::query()
            ->where('user_id', $request->user()->id)
            ->where('reported_at', '>=', $request->from())
            ->where('reported_at', '<', $request->to())
            ->orderByDesc('reported_at')
            ->orderByDesc('id'));
        $tasks = $this->history->tasks($request->user(), $page->items());

        return response()->json([
            'data' => array_map(fn (SyncEventLog $event) => (new SyncEventResource($event, $tasks[$event->id] ?? null))->resolve($request), $page->items()),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
