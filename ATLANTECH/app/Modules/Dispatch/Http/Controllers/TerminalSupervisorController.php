<?php

namespace App\Modules\Dispatch\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Dispatch\Http\Requests\TerminalSupervisorIndexRequest;
use App\Modules\Dispatch\Http\Resources\TerminalSupervisorCollection;
use App\Modules\Dispatch\Services\TerminalSupervisors;
use App\Modules\Dispatch\Services\YardTasks;
use App\Modules\MasterData\Models\Terminal;

/**
 * GET /api/v1/terminals/{terminal}/supervisors (P5-M4): the active supervisors of the terminal by name, with the number of open
 * yard tasks each one has; 401, 403, 404, 422.
 */
class TerminalSupervisorController extends Controller
{
    public function __invoke(TerminalSupervisorIndexRequest $request, Terminal $terminal, TerminalSupervisors $supervisors, YardTasks $tasks): TerminalSupervisorCollection
    {
        $query = $supervisors->of($terminal->id)
            ->select('users.*')
            ->selectSub($tasks->open($terminal->id)->selectRaw('count(*)')->whereColumn('plan_components.assigned_user_id', 'users.id'), 'open_tasks')
            ->orderBy('name')
            ->orderBy('id');

        return new TerminalSupervisorCollection($request->page()->paginate($query));
    }
}
