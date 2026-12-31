<?php

namespace App\Modules\Dispatch\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Dispatch\Services\SupervisorRoster;
use App\Modules\MasterData\Http\Requests\ShiftScheduleIndexRequest;
use App\Modules\MasterData\Http\Requests\StoreShiftScheduleRequest;
use App\Modules\MasterData\Http\Resources\ShiftScheduleCollection;
use App\Modules\MasterData\Http\Resources\ShiftScheduleResource;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\TerminalSupervisorSchedule;
use App\Modules\MasterData\Services\ShiftScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The shifts of a terminal's yard supervisors (P5-M5): read with `port-state.read`, written by the CT Administrator
 * (`supervisor-roster.manage`). The same shapes as the pilot schedules (P2-F3).
 */
class SupervisorScheduleController extends Controller
{
    /**
     * GET /api/v1/terminals/{terminal}/supervisor-schedules: a page by date, shift start and id; required `from`, `to`; 401, 403,
     * 404, 422.
     */
    public function index(ShiftScheduleIndexRequest $request, Terminal $terminal): ShiftScheduleCollection
    {
        $filters = $request->validated();

        $query = $terminal->supervisorSchedules()
            ->select('terminal_supervisor_schedules.*')
            ->join('port_shifts', 'port_shifts.id', '=', 'terminal_supervisor_schedules.port_shift_id')
            ->with(['supervisorUser', 'portShift'])
            ->whereBetween('shift_date', [$filters['from'], $filters['to']])
            ->when(isset($filters['user_id']), fn ($query) => $query->where('supervisor_user_id', $filters['user_id']))
            ->when(isset($filters['port_shift_id']), fn ($query) => $query->where('port_shift_id', $filters['port_shift_id']))
            ->orderBy('shift_date')
            ->orderBy('port_shifts.start_time')
            ->orderBy('terminal_supervisor_schedules.id');

        return new ShiftScheduleCollection($request->page()->paginate($query));
    }

    /**
     * POST /api/v1/terminals/{terminal}/supervisor-schedules: 201 with the saved entries; 401, 403, 404, 409 inactive terminal, 422
     * (`errors.schedules.*` on `entries.N.*`).
     */
    public function store(StoreShiftScheduleRequest $request, Terminal $terminal, ShiftScheduleService $schedules): JsonResponse
    {
        $created = $schedules->addSupervisorEntries($terminal->id, $request->validated('entries'), $request->user()->id);

        return response()->json(['data' => ShiftScheduleResource::collection($created->load(['supervisorUser', 'portShift']))->resolve()], 201);
    }

    /**
     * DELETE /api/v1/terminals/{terminal}/supervisor-schedules/{supervisorSchedule}: 204; 401, 403, 404, 409
     * (`errors.schedules.last_supervisor`), 422 (`errors.schedules.past_date`).
     */
    public function destroy(Request $request, Terminal $terminal, TerminalSupervisorSchedule $supervisorSchedule, SupervisorRoster $roster): Response
    {
        $roster->remove($supervisorSchedule, $request->user(), $request->method().' /'.$request->path());

        return response()->noContent();
    }
}
