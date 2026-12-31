<?php

namespace App\Modules\Recommendation\Completion;

use App\Modules\AiBridge\Completion\CompletionHandler;
use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\RunOutcome;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Recommendation\Enums\EntryWindowProposalStatus;
use App\Modules\Recommendation\Models\EntryWindowProposal;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Audit\AuditService;

/**
 * PART1_RUN completions (CT-14, FR-EW-08). A run that brought a proposal replaces the earlier ones of its request. A failed
 * run, or one without a proposal (`ENV_DATA_UNAVAILABLE`), changes nothing. The request status does not move (SM-4).
 */
class Part1CompletionHandler implements CompletionHandler
{
    public function __construct(private readonly AuditService $audit) {}

    public function handle(CompletionMessage $completion, ?RunOutcome $outcome): void
    {
        if ($outcome->failed()) {
            return;
        }

        $run = Part1Run::query()->findOrFail($completion->runId);

        if ($run->entry_window_proposal_id === null) {
            return;
        }

        $request = BerthingRequest::query()->lockForUpdate()->findOrFail($run->berthing_request_id);

        $this->replaceEarlierProposals($request, $run->entry_window_proposal_id);
    }

    /**
     * Earlier means a lower id: a newer run's proposal is inserted later, so a late completion never replaces it. A CONFIRMED
     * one is left over from a reopen only while the request is CUSTOMS_APPROVED. REJECTED ones keep their reason.
     */
    private function replaceEarlierProposals(BerthingRequest $request, int $proposalId): void
    {
        $replaceable = [EntryWindowProposalStatus::Proposed];

        if ($request->status === BerthingRequestStatus::CustomsApproved) {
            $replaceable[] = EntryWindowProposalStatus::Confirmed;
        }

        $earlier = EntryWindowProposal::query()
            ->where('berthing_request_id', $request->id)
            ->where('id', '<', $proposalId)
            ->whereIn('status', $replaceable)
            ->lockForUpdate()
            ->get();

        foreach ($earlier as $proposal) {
            $proposal->update(['status' => EntryWindowProposalStatus::Replaced]);
            $this->audit->recordUpdated($proposal, null);
        }
    }
}
