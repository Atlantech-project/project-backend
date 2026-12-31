<?php

namespace App\Modules\Dispatch\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Dispatch\Http\Requests\AssignSupervisorRequest;
use App\Modules\Dispatch\Http\Resources\YardTaskResource;
use App\Modules\Dispatch\Services\RosterRule;
use App\Modules\Dispatch\Services\SupervisorAssignment;
use App\Modules\Dispatch\Services\YardTasks;
use App\Modules\MasterData\Models\Terminal;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/terminals/{terminal}/supervisor-assignments (P5-M4), by the terminal officer: `ability:terminal-ops.assign`. Puts one
 * supervisor on 1 to 50 yard tasks, all or none, and answers 200 with them; 401, 403, 404, 409, 422.
 */
class SupervisorAssignmentController extends Controller
{
    public function __invoke(AssignSupervisorRequest $request, Terminal $terminal, SupervisorAssignment $assignment, YardTasks $tasks, RosterRule $roster): JsonResponse
    {
        $ids = $assignment->assign(
            $terminal->id,
            (int) $request->validated('supervisor_user_id'),
            $request->tasks(),
            $request->user(),
            $request->method().' /'.$request->path(),
        );
        $saved = $tasks->withDetails($tasks->of($terminal->id))->findMany($ids)->sortBy(fn ($task) => array_search($task->id, $ids, true))->values();

        $roster->mark($saved);

        return response()->json(['data' => YardTaskResource::collection($saved)->resolve($request)]);
    }
}
