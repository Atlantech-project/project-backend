<?php

namespace App\Modules\Recommendation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Berthing\Http\Controllers\BerthingRequestController;
use App\Modules\Berthing\Http\Resources\BerthingRequestResource;
use App\Modules\Recommendation\Http\Requests\ConfirmEntryWindowRequest;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Services\EntryWindowConfirmation;

/**
 * POST /api/v1/entry-window-proposals/{entryWindowProposal}/confirm (P4-J3, FR-EW-10, FR-EW-11), by Port Authority Staff:
 * `ability:entry-window.decide` and `version.token`. Answers with the request, now `ENTRY_WINDOW_CONFIRMED`; the
 * recommendation arrives by SSE. 409 for a stale version or a window that can no longer be confirmed.
 */
class ConfirmEntryWindowController extends Controller
{
    public function __invoke(
        ConfirmEntryWindowRequest $request,
        EntryWindowProposal $entryWindowProposal,
        EntryWindowConfirmation $confirmation,
    ): BerthingRequestResource {
        $confirmed = $confirmation->confirm(
            $entryWindowProposal,
            (int) $request->validated('window_id'),
            $request->validated('version'),
            $request->user(),
            $request->method().' /'.$request->path(),
        );

        return new BerthingRequestResource($confirmed->load(BerthingRequestController::DETAIL_RELATIONS));
    }
}
