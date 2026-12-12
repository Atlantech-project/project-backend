<?php

namespace App\Modules\AiBridge\Mock\Writers;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\MockConnection;
use App\Modules\AiBridge\Mock\MockJob;
use App\Modules\AiBridge\Mock\MockOutcome;

/**
 * Mock of `w_validate` for `queue:validate` (CT-19 §3, CT-13). A validation has no run row and writes nothing: the answer is
 * the `validation_result` of the C-06. `NO_RESPONSE` sends nothing, so the Backend's "validation unavailable" case runs.
 */
class ValidationWriter implements MockResultWriter
{
    public function __construct(private readonly MockConnection $connection) {}

    public function jobType(): AiJobType
    {
        return AiJobType::Validation;
    }

    public function scenarios(): array
    {
        return ['VALID', 'VIOLATIONS', 'NO_RESPONSE'];
    }

    /**
     * The vessel of the request the subject belongs to: an OVERRIDE is checked against a recommendation, a
     * YARD_ADJUSTMENT against a yard recommendation (CT-13).
     */
    public function vesselName(MockJob $job): ?string
    {
        $db = $this->connection->for($this->jobType());
        $subjectId = (int) ($job->payload['subject_id'] ?? 0);

        $query = $job->payload['validation_type'] === 'YARD_ADJUSTMENT'
            ? $db->table('terminal_recommendations')->join('recommendations', 'recommendations.id', '=', 'terminal_recommendations.recommendation_id')->where('terminal_recommendations.id', $subjectId)
            : $db->table('recommendations')->where('recommendations.id', $subjectId);

        $name = $query->join('berthing_requests', 'berthing_requests.id', '=', 'recommendations.berthing_request_id')
            ->join('vessels', 'vessels.id', '=', 'berthing_requests.vessel_id')->value('vessels.name');

        return is_string($name) ? $name : null;
    }

    public function write(MockJob $job, string $scenario): ?MockOutcome
    {
        if ($scenario === 'NO_RESPONSE') {
            return null;
        }

        $violations = $scenario === 'VIOLATIONS' ? [$this->violation($job)] : [];

        return MockOutcome::done($scenario === 'VIOLATIONS' ? 'VIOLATIONS' : 'VALID', ['validation_result' => [
            'validation_type' => $job->payload['validation_type'],
            'subject_id' => $job->payload['subject_id'],
            'valid' => $violations === [],
            'violations' => $violations,
        ]]);
    }

    public function fail(MockJob $job, string $errorCategory): MockOutcome
    {
        return MockOutcome::failed($errorCategory);
    }

    /**
     * @return array<string, mixed>
     */
    private function violation(MockJob $job): array
    {
        if ($job->payload['validation_type'] === 'YARD_ADJUSTMENT') {
            return [
                'kind' => 'STRUCTURAL',
                'constraint_type_code' => 'YARD_SLOT_OCCUPIED',
                'is_hard_safety_limit' => false,
                'message_key' => 'validation.yard.slot_occupied',
                'detail' => 'Mock scenario: the proposed slot is held by another recommendation',
                'change_index' => null,
                'manifest_entry_id' => $job->payload['proposed_change']['placements'][0]['manifest_entry_id'] ?? null,
            ];
        }

        return [
            'kind' => 'SAFETY',
            'constraint_type_code' => 'MIN_UKC_M',
            'is_hard_safety_limit' => true,
            'message_key' => 'validation.ukc.below_minimum',
            'detail' => 'Mock scenario: UKC 0.4 m is below the minimum 0.8 m',
            'change_index' => null,
            'manifest_entry_id' => null,
        ];
    }
}
