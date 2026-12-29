<?php

namespace App\Modules\Recommendation\Completion;

use App\Modules\AiBridge\Completion\CompletionHandler;
use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\RunOutcome;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Models\AiJobDispatch;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\Recommendation\Enums\RecommendationPurpose;
use App\Modules\Recommendation\Enums\RecommendationStatus;
use App\Modules\Recommendation\Events\Part2RequestResolved;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\Part2TriggerInbox;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * PART2_SOLVE completions (CT-14, CT-10). The worker wrote the recommendations, replaced the previous versions and filled
 * `result_detail`; the Backend moves each request, audits the replaced versions and sends the triggers held meanwhile.
 *
 * Nothing here may refuse: an exception rolls back the router's claim, and the poller would retry the run forever.
 */
class Part2SolveCompletionHandler implements CompletionHandler
{
    private const string ROUTE = 'ai:PART2_SOLVE';

    public function __construct(
        private readonly BerthingRequestTransitions $transitions,
        private readonly AuditService $audit,
        private readonly Part2TriggerInbox $inbox,
    ) {}

    public function handle(CompletionMessage $completion, ?RunOutcome $outcome): void
    {
        $run = SolverRun::query()->findOrFail($completion->runId);
        $results = $this->results($run);
        $recommendations = $run->recommendations()->findMany($results->filter())->keyBy('id');
        // A failed run always has a category: null tells staff that the solve worked and found no plan (Q4).
        $errorCategory = $outcome->failed() ? $outcome->errorCategory ?? 'INTERNAL_ERROR' : null;

        // Ascending, the order of every other writer that locks several requests.
        $requests = BerthingRequest::query()->whereKey($results->keys())->orderBy('id')->lockForUpdate()->get();

        foreach ($requests as $request) {
            $recommendation = $this->recommendationOf($request, $results[$request->id], $recommendations);

            if ($recommendation?->purpose === RecommendationPurpose::DelayReplan) {
                Log::notice('A DELAY_REPLAN proposal is not handled yet (P5-O7).', $this->logContext($run, $request, $recommendation));

                continue;
            }

            if ($recommendation !== null) {
                $this->auditReplacedVersion($recommendation);
            }

            $this->resolve($run, $request, $recommendation, $errorCategory);
        }

        $this->inbox->sendHeldAfterCommit();
    }

    /**
     * Every request of the solve with its recommendation id, or null. The dispatch adds the requests the result does not
     * list: a failed run lists none.
     *
     * @return Collection<int, int|null>
     */
    private function results(SolverRun $run): Collection
    {
        $payload = AiJobDispatch::query()->where('job_type', RunJobType::Part2Solve)->where('run_id', $run->id)->first()?->payload;
        $sent = collect(data_get($payload, 'triggers.*.berthing_request_ids'))->flatten();

        return collect($run->result_detail['requests'] ?? [])
            ->pluck('recommendation_id', 'request_id')
            ->union($sent->mapWithKeys(fn (int $id): array => [$id => null]));
    }

    /**
     * @param  Collection<int, Recommendation>  $recommendations  Of this run, by id.
     */
    private function recommendationOf(BerthingRequest $request, ?int $id, Collection $recommendations): ?Recommendation
    {
        if ($id === null) {
            return null;
        }

        $recommendation = $recommendations->get($id);

        if ($recommendation?->berthing_request_id !== $request->id) {
            Log::error('The result of a solve names a recommendation that is not of this run and request.', [
                'berthing_request_id' => $request->id,
                'recommendation_id' => $id,
            ]);

            return null;
        }

        return $recommendation;
    }

    /**
     * Move a solved request and announce the result. A request that left these two statuses during the solve is not waiting
     * for one any more (Q6). The status is checked here and not left to `transition()`, which refuses with an exception.
     */
    private function resolve(SolverRun $run, BerthingRequest $request, ?Recommendation $recommendation, ?string $errorCategory): void
    {
        if (! in_array($request->status, [BerthingRequestStatus::EntryWindowConfirmed, BerthingRequestStatus::RecommendationGenerated], true)) {
            Log::warning('The result of a solve is not announced: the request does not wait for one any more.', $this->logContext($run, $request, $recommendation));

            return;
        }

        if ($recommendation === null) {
            event(new Part2RequestResolved($run->id, $request->id, null, $errorCategory));

            return;
        }

        if ($request->status === BerthingRequestStatus::EntryWindowConfirmed) {
            $this->transitions->transition($request, BerthingRequestStatus::RecommendationGenerated, null, self::ROUTE);
        }

        event(new Part2RequestResolved($run->id, $request->id, $recommendation->id));
    }

    /**
     * The worker replaced the previous version in its own transaction and cannot write `audit_logs` (CT-10 v1.3). Its old
     * status is not stored anywhere: PENDING_REVIEW is the only possible one until P4-K4 (Q11).
     */
    private function auditReplacedVersion(Recommendation $recommendation): void
    {
        $previous = Recommendation::query()
            ->where('berthing_request_id', $recommendation->berthing_request_id)
            ->where('purpose', RecommendationPurpose::Initial)
            ->where('id', '<', $recommendation->id)
            ->latest('id')
            ->first();

        if ($previous?->status !== RecommendationStatus::Replaced) {
            return;
        }

        $this->audit->record(AuditLogAction::StatusChange, $previous->getTable(), $previous->id, null,
            ['status' => RecommendationStatus::PendingReview->value],
            ['status' => RecommendationStatus::Replaced->value, 'replaced_by_recommendation_id' => $recommendation->id],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function logContext(SolverRun $run, BerthingRequest $request, ?Recommendation $recommendation): array
    {
        return [
            'solver_run_id' => $run->id,
            'berthing_request_id' => $request->id,
            'status' => $request->status->value,
            'recommendation_id' => $recommendation?->id,
        ];
    }
}
