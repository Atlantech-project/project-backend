<?php

namespace App\Modules\AiBridge\Services;

use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The stale half of the sweeper (DEC-04): a run RUNNING longer than `run_stale_after_seconds` is marked FAILED / TIMEOUT.
 * The update is guarded by `status = 'RUNNING'`, so a worker that finished meanwhile wins, and a worker that finishes
 * later changes nothing (CT-08 §6 step 6). `result_handled_at` stays NULL: the completion poller handles the failure
 * like a FAILED C-06 (CT-14, P3-I3).
 */
class StaleRunSweeper
{
    private const string LIMIT_SETTING_KEY = 'run_stale_after_seconds';

    /**
     * A port setting below this is ignored, so a wrong value cannot fail every RUNNING run at once (CT-18 v1.3).
     */
    private const int MIN_LIMIT_SECONDS = 60;

    public function __construct(private readonly AuditService $audit) {}

    /**
     * @return int Runs marked as failed.
     */
    public function sweep(): int
    {
        $cutoff = now()->subSeconds($this->limitSeconds());
        $failed = 0;

        foreach (RunJobType::cases() as $type) {
            $ids = DB::table($type->runTable())
                ->where('status', 'RUNNING')
                ->where('started_at', '<', $cutoff)
                ->orderBy('id')
                ->limit((int) config('ai.sweep_batch_size'))
                ->pluck('id');

            foreach ($ids as $id) {
                $failed += $this->audit->transaction(function () use ($type, $id, $cutoff): int {
                    $columns = $this->failureOf($type);

                    $updated = DB::table($type->runTable())
                        ->where('id', $id)
                        ->where('status', 'RUNNING')
                        ->where('started_at', '<', $cutoff)
                        ->update($columns + ['finished_at' => now()]);

                    if ($updated === 1) {
                        $this->audit->record(AuditLogAction::StatusChange, $type->runTable(), (int) $id, null,
                            ['status' => 'RUNNING'],
                            ['status' => $columns['status'], 'error_category' => 'TIMEOUT'],
                        );
                        Log::warning('A stale AI run was marked as failed.', ['job_type' => $type->value, 'run_id' => $id]);
                    }

                    return $updated;
                });
            }
        }

        return $failed;
    }

    /**
     * The AI Team's port setting when it exists and is at least 60 s, the Backend fallback otherwise (Q9, CT-18 v1.3).
     * Read with the query builder: the bridge uses only the shared kernel.
     */
    private function limitSeconds(): int
    {
        $fallback = (int) config('ai.run_stale_after_seconds');
        $setting = DB::table('port_settings')->where('setting_key', self::LIMIT_SETTING_KEY)->value('setting_value');

        if ($setting === null) {
            return $fallback;
        }

        if ((int) $setting < self::MIN_LIMIT_SECONDS) {
            Log::warning('The run_stale_after_seconds port setting is below the minimum; the fallback is used.', [
                'setting' => $setting,
                'minimum' => self::MIN_LIMIT_SECONDS,
                'fallback' => $fallback,
            ]);

            return $fallback;
        }

        return (int) $setting;
    }

    /**
     * Each run table says "failed by timeout" with its own columns and CHECK constraints.
     *
     * @return array<string, string>
     */
    private function failureOf(RunJobType $type): array
    {
        return match ($type) {
            RunJobType::Part1Run => ['status' => 'FAILED'],
            RunJobType::Part2Solve => ['status' => 'ERROR', 'result_detail' => json_encode(['error_category' => 'TIMEOUT'], JSON_THROW_ON_ERROR)],
            RunJobType::YardPlacement => ['status' => 'FAILED', 'outcome' => 'GENERATION_FAILED', 'error_category' => 'TIMEOUT'],
            RunJobType::BaplieParse => ['status' => 'FAILED', 'error_category' => 'TIMEOUT'],
        };
    }
}
