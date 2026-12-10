<?php

namespace App\Modules\AiBridge\Mock\Writers;

use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Mock\MockConnection;
use App\Modules\AiBridge\Mock\MockJob;
use App\Modules\AiBridge\Mock\RunNoLongerRunning;
use Illuminate\Database\ConnectionInterface;

/**
 * What the writers of a queue with a run row share: the connection and the guarded final update (CT-08 §6 step 6).
 */
abstract class AbstractRunWriter implements MockResultWriter
{
    public function __construct(protected readonly MockConnection $connection) {}

    protected function db(): ConnectionInterface
    {
        return $this->connection->for($this->jobType());
    }

    /**
     * The final update of the run, only while it is still RUNNING. `finished_at` is set here.
     *
     * @param  array<string, mixed>  $columns
     *
     * @throws RunNoLongerRunning
     */
    protected function finishRun(MockJob $job, array $columns): void
    {
        $table = RunJobType::fromJobType($job->type)->runTable();

        $changed = $this->db()->table($table)->where('id', $job->runId)->where('status', 'RUNNING')
            ->update([...$columns, 'finished_at' => $this->db()->raw('UTC_TIMESTAMP()')]);

        if ($changed === 0) {
            throw RunNoLongerRunning::forRun($table, $job->runId);
        }
    }

    protected function vesselNameOfRequest(?int $berthingRequestId): ?string
    {
        if ($berthingRequestId === null) {
            return null;
        }

        $name = $this->db()->table('berthing_requests')->join('vessels', 'vessels.id', '=', 'berthing_requests.vessel_id')
            ->where('berthing_requests.id', $berthingRequestId)->value('vessels.name');

        return is_string($name) ? $name : null;
    }
}
