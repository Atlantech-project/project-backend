<?php

namespace App\Modules\Dispatch\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Dispatch\Http\Requests\YardTaskIndexRequest;
use App\Modules\Dispatch\Http\Resources\YardTaskCollection;
use App\Modules\Dispatch\Services\RosterRule;
use App\Modules\Dispatch\Services\YardTasks;
use App\Modules\MasterData\Models\Terminal;

/**
 * GET /api/v1/terminals/{terminal}/operations-tasks (P5-M4): `state` `open` (default) is the work still to do of the confirmed plans at
 * this terminal, next first; `done` is every executed task, whatever became of its plan, latest first. Filters
 * `supervisor_user_id` and `unassigned`; 401, 403, 404, 422.
 */
class YardTaskController extends Controller
{
    public function __invoke(YardTaskIndexRequest $request, Terminal $terminal, YardTasks $tasks, RosterRule $roster): YardTaskCollection
    {
        $filters = $request->validated();
        $isDone = ($filters['state'] ?? 'open') === 'done';

        $query = ($isDone ? $tasks->done($terminal->id) : $tasks->open($terminal->id))
            ->when(isset($filters['supervisor_user_id']), fn ($query) => $query->where('assigned_user_id', $filters['supervisor_user_id']))
            ->when(isset($filters['unassigned']), fn ($query) => $request->boolean('unassigned')
                ? $query->whereNull('assigned_user_id')
                : $query->whereNotNull('assigned_user_id'))
            ->orderBy('planned_start', $isDone ? 'desc' : 'asc')
            ->orderBy('id', $isDone ? 'desc' : 'asc');

        $page = $request->page()->paginate($tasks->withDetails($query));
        $roster->mark($page->items());

        return new YardTaskCollection($page);
    }
}
