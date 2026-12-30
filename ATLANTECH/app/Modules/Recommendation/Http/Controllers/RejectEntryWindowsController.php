<?php

namespace App\Modules\Recommendation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Recommendation\Http\Requests\ReasonedEntryWindowDecisionRequest;
use App\Modules\Recommendation\Http\Resources\Part1ResultResource;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Services\EntryWindowDecisions;

/**
 * POST /api/v1/entry-window-proposals/{entryWindowProposal}/reject (P4-J4, FR-EW-12), by Port Authority Staff:
 * `ability:entry-window.decide` and `version.token`. Answers 200 with the Part 1 result. Allowed in READ_ONLY (SM-4);
 * the licence hook does not read that yet (P2-D5).
 */
class RejectEntryWindowsController extends Controller
{
    public function __invoke(
        ReasonedEntryWindowDecisionRequest $request,
        EntryWindowProposal $entryWindowProposal,
        EntryWindowDecisions $decisions,
    ): Part1ResultResource {
        $run = $decisions->rejectAll(
            $entryWindowProposal,
            $request->validated('version'),
            $request->validated('reason'),
            $request->user(),
            $request->method().' /'.$request->path(),
        );

        return new Part1ResultResource($run->load(Part1ResultResource::RELATIONS));
    }
}
