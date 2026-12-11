<?php

namespace App\Modules\AiBridge\Mock\Writers;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\CompletionSender;
use App\Modules\AiBridge\Mock\MockJob;
use App\Modules\AiBridge\Mock\MockOutcome;
use App\Modules\AiBridge\Mock\RunNoLongerRunning;

/**
 * Mock of `w_yard` for `queue:yard` (CT-19 §3, CT-11, CT-15). Places the containers of the request's ACTIVE BAPLIE in the
 * free slots of the terminal, in order, and sets the AI columns of the `terminal_recommendations` row and the `yard_runs`
 * row. As the real worker does, it re-checks that the row is still `YARD_REC_REQUESTED` before it writes, and a plan that
 * places no container is `GENERATION_FAILED` with `INFEASIBLE`.
 */
class YardWriter extends AbstractRunWriter
{
    public function jobType(): AiJobType
    {
        return AiJobType::YardPlacement;
    }

    public function scenarios(): array
    {
        return ['YARD_REC_GENERATED', 'GENERATION_FAILED'];
    }

    public function vesselName(MockJob $job): ?string
    {
        $name = $this->db()->table('terminal_recommendations')
            ->join('recommendations', 'recommendations.id', '=', 'terminal_recommendations.recommendation_id')
            ->join('berthing_requests', 'berthing_requests.id', '=', 'recommendations.berthing_request_id')
            ->join('vessels', 'vessels.id', '=', 'berthing_requests.vessel_id')
            ->where('terminal_recommendations.id', $this->recommendationId($job))->value('vessels.name');

        return is_string($name) ? $name : null;
    }

    public function write(MockJob $job, string $scenario): ?MockOutcome
    {
        $recommendationId = $this->recommendationId($job);
        $this->lockRequested($recommendationId);

        if ($scenario === 'GENERATION_FAILED') {
            return $this->fail($job, 'INFEASIBLE');
        }

        $entries = $this->manifestEntryIds($recommendationId);
        $slots = $this->freeSlots($recommendationId, count($entries));
        $placed = min(count($entries), count($slots));

        if ($placed === 0) {
            return $this->fail($job, 'INFEASIBLE');
        }

        foreach (array_slice($entries, 0, $placed) as $index => $entryId) {
            $this->db()->table('yard_placement_items')->insert([
                'terminal_recommendation_id' => $recommendationId,
                'rec_type' => 'YARD_PLACEMENT',
                'manifest_entry_id' => $entryId,
                'yard_block_id' => $slots[$index]->yard_block_id,
                'yard_slot_id' => $slots[$index]->id,
            ]);
        }

        $this->db()->table('terminal_recommendations')->where('id', $recommendationId)->update([
            'lifecycle_status' => 'YARD_REC_GENERATED',
            'confidence' => round($placed / count($entries), 3),
            'failure_reason' => null,
        ]);
        $this->finishRun($job, [
            'status' => 'DONE',
            'outcome' => 'YARD_REC_GENERATED',
            'retry_count' => 0,
            'result_detail' => json_encode(['in_scope_count' => count($entries), 'placed_count' => $placed, 'failure_reason' => null], JSON_THROW_ON_ERROR),
            'worker_version' => CompletionSender::WORKER_VERSION,
        ]);

        return MockOutcome::done('YARD_REC_GENERATED', ['terminal_recommendation_id' => $recommendationId]);
    }

    public function fail(MockJob $job, string $errorCategory): MockOutcome
    {
        $recommendationId = $this->recommendationId($job);
        $message = $errorCategory === 'INFEASIBLE' ? 'No container could be placed in the free slots of the terminal' : 'Mock worker failed on purpose';

        $this->db()->table('terminal_recommendations')->where('id', $recommendationId)->where('lifecycle_status', 'YARD_REC_REQUESTED')->update([
            'lifecycle_status' => 'GENERATION_FAILED',
            'confidence' => null,
            'failure_reason' => "{$errorCategory}: {$message}",
        ]);
        $this->finishRun($job, [
            'status' => 'FAILED',
            'outcome' => 'GENERATION_FAILED',
            'error_category' => $errorCategory,
            'retry_count' => 0,
            'result_detail' => json_encode(['failure_reason' => ['error_category' => $errorCategory, 'message' => $message]], JSON_THROW_ON_ERROR),
            'worker_version' => CompletionSender::WORKER_VERSION,
        ]);

        return MockOutcome::failed($errorCategory, 'GENERATION_FAILED', ['terminal_recommendation_id' => $recommendationId]);
    }

    /**
     * Read from the run row, not the payload: a message that failed validation has no usable payload.
     */
    private function recommendationId(MockJob $job): int
    {
        return (int) $this->db()->table('yard_runs')->where('id', $job->runId)->value('terminal_recommendation_id');
    }

    /**
     * @throws RunNoLongerRunning When a newer request already reset the row (CT-11 step 3).
     */
    private function lockRequested(int $recommendationId): void
    {
        $status = $this->db()->table('terminal_recommendations')->where('id', $recommendationId)->lockForUpdate()->value('lifecycle_status');

        if ($status !== 'YARD_REC_REQUESTED') {
            throw RunNoLongerRunning::forRun('terminal_recommendations', $recommendationId);
        }
    }

    /**
     * @return list<int> Manifest entries of the ACTIVE BAPLIE of the request, in manifest order.
     */
    private function manifestEntryIds(int $terminalRecommendationId): array
    {
        return $this->db()->table('terminal_recommendations')
            ->join('recommendations', 'recommendations.id', '=', 'terminal_recommendations.recommendation_id')
            ->join('baplie_files', fn ($join) => $join->on('baplie_files.berthing_request_id', '=', 'recommendations.berthing_request_id')->where('baplie_files.status', 'ACTIVE'))
            ->join('container_manifest_entries', 'container_manifest_entries.baplie_file_id', '=', 'baplie_files.id')
            ->where('terminal_recommendations.id', $terminalRecommendationId)
            ->orderBy('container_manifest_entries.id')->pluck('container_manifest_entries.id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * Free ACTIVE slots of the terminal, not held by another yard recommendation's items.
     *
     * @return list<object{id: int, yard_block_id: int}>
     */
    private function freeSlots(int $terminalRecommendationId, int $limit): array
    {
        $terminalId = $this->db()->table('terminal_recommendations')->where('id', $terminalRecommendationId)->value('terminal_id');

        return $this->db()->table('yard_slots')
            ->join('yard_blocks', 'yard_blocks.id', '=', 'yard_slots.yard_block_id')
            ->join('yard_zones', 'yard_zones.id', '=', 'yard_blocks.yard_zone_id')
            ->join('storage_facilities', 'storage_facilities.id', '=', 'yard_zones.container_yard_id')
            ->where('storage_facilities.terminal_id', $terminalId)->where('yard_slots.status', 'ACTIVE')->whereNull('yard_slots.container_id')
            ->whereNotIn('yard_slots.id', fn ($query) => $query->select('yard_slot_id')->from('yard_placement_items')->whereNotNull('yard_slot_id'))
            ->orderBy('yard_slots.yard_block_id')->orderBy('yard_slots.id')->limit($limit)
            ->get(['yard_slots.id', 'yard_slots.yard_block_id'])->all();
    }
}
