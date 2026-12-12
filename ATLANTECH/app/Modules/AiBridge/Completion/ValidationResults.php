<?php

namespace App\Modules\AiBridge\Completion;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * VALIDATION results kept in Redis under their `job_id` for `validation_result_ttl_seconds` (CT-13 step 4). The sender of
 * the VALIDATION job (P3-H6) reads them with `find()`; after the TTL the result is gone and the sender treats it as unavailable.
 */
class ValidationResults
{
    private const string TTL_SETTING_KEY = 'validation_result_ttl_seconds';

    /**
     * @param  array<string, mixed>  $result
     */
    public function store(string $jobId, array $result): void
    {
        Redis::connection('ai')->setex($this->key($jobId), $this->ttlSeconds(), json_encode($result, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $jobId): ?array
    {
        $stored = Redis::connection('ai')->get($this->key($jobId));

        return is_string($stored) ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    private function key(string $jobId): string
    {
        return "ai:validation-result:{$jobId}";
    }

    /**
     * The port setting when the AI Team has seeded it, the Backend fallback otherwise (CT-18). Read with the query builder:
     * the bridge uses only the shared kernel.
     */
    private function ttlSeconds(): int
    {
        $setting = DB::table('port_settings')->where('setting_key', self::TTL_SETTING_KEY)->value('setting_value');

        return $setting !== null && (int) $setting > 0 ? (int) $setting : (int) config('ai.validation_result_ttl_seconds');
    }
}
