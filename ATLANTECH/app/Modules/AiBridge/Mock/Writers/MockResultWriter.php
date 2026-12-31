<?php

namespace App\Modules\AiBridge\Mock\Writers;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\MockJob;
use App\Modules\AiBridge\Mock\MockOutcome;
use App\Modules\AiBridge\Mock\MockRunFailed;
use App\Modules\AiBridge\Mock\RunNoLongerRunning;

/**
 * The part of a mock worker that is different for each queue: its scenarios (CT-19 §3) and the rows it writes (CT-15).
 * The common steps (validate, claim, one transaction, C-06 after commit) are in MockWorker.
 */
interface MockResultWriter
{
    public function jobType(): AiJobType;

    /**
     * The scenarios of the queue in CT-19 §3 order; the first is the default.
     *
     * @return list<string>
     */
    public function scenarios(): array;

    /**
     * The name of the vessel the job is about, for the `[MOCK:<SCENARIO>]` tag. Null when it cannot be found.
     */
    public function vesselName(MockJob $job): ?string;

    /**
     * Writes the rows of the scenario and finishes the run, in the caller's transaction; the run is RUNNING. Returns
     * null when the scenario sends no C-06 (`NO_RESPONSE`).
     *
     * @throws RunNoLongerRunning When the guarded final update touched no row.
     * @throws MockRunFailed When the rows written so far must be rolled back and the run ends as FAILED.
     */
    public function write(MockJob $job, string $scenario): ?MockOutcome;

    /**
     * Finishes the run as FAILED with the category, for a job that cannot be played (invalid envelope, writer error).
     *
     * @throws RunNoLongerRunning
     */
    public function fail(MockJob $job, string $errorCategory): MockOutcome;
}
