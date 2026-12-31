<?php

namespace App\Modules\Plan\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\TerminalScope;
use App\Modules\Plan\Http\Requests\OperationalPlanIndexRequest;
use App\Modules\Plan\Http\Resources\OperationalPlanCollection;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Shared\Http\Validation\ZonedDateTime;

/**
 * Operational plans (P-39): `ability:port-state.read`. A terminal-scoped role sees only the plans of its terminal's requests.
 */
class OperationalPlanController extends Controller
{
    private const array RELATIONS = ['berthingRequest.vessel', 'berthingRequest.requestedTerminal', 'berthComponent.berth', 'confirmedBy'];

    public function __construct(private readonly TerminalScope $terminalScope) {}

    /**
     * GET /api/v1/operational-plans: a page, last confirmed first; filters `status`, `terminal_id`, `vessel_id`, `q`,
     * and `planned_from` / `planned_to` (plans whose time at the berth touches the period); 401, 403, 422.
     */
    public function index(OperationalPlanIndexRequest $request): OperationalPlanCollection
    {
        $filters = $request->validated();
        $user = $request->user();

        if (isset($filters['terminal_id'])) {
            $this->terminalScope->authorize($request, $user, (int) $filters['terminal_id']);
        }

        $query = OperationalPlan::query()->with(self::RELATIONS)
            ->whereHas('berthingRequest', function ($berthingRequest) use ($filters, $user) {
                $this->terminalScope->restrict($berthingRequest, 'requested_terminal_id', $user);

                $berthingRequest
                    ->when(isset($filters['terminal_id']), fn ($query) => $query->where('requested_terminal_id', $filters['terminal_id']))
                    ->when(isset($filters['vessel_id']), fn ($query) => $query->where('vessel_id', $filters['vessel_id']))
                    ->when(isset($filters['q']), function ($query) use ($filters) {
                        $text = addcslashes($filters['q'], '\%_');

                        return $query->whereHas('vessel', fn ($vessel) => $vessel->where(fn ($match) => $match
                            ->where('imo_number', 'like', $text.'%')
                            ->orWhere('name', 'like', '%'.$text.'%')));
                    });
            })
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['planned_from']), fn ($query) => $query->whereHas('berthComponent', fn ($berthing) => $berthing
                ->where('planned_end', '>=', ZonedDateTime::toUtc($filters['planned_from']))))
            ->when(isset($filters['planned_to']), fn ($query) => $query->whereHas('berthComponent', fn ($berthing) => $berthing
                ->where('planned_start', '<=', ZonedDateTime::toUtc($filters['planned_to']))))
            ->orderByDesc('confirmed_at')
            ->orderByDesc('id');

        return new OperationalPlanCollection($request->page()->paginate($query));
    }
}
