<?php

namespace App\Modules\AiBridge\Mock;

use App\Modules\AiBridge\Enums\AiJobType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JsonException;

/**
 * Which scenario a mock worker plays for a job (CT-19 §2). The first match wins: the `[MOCK:<SCENARIO>]` tag in the
 * vessel name, then the `mock_scenario` port setting (JSON, one scenario per queue), then the first scenario of the queue.
 * An unknown name is logged and treated as absent.
 */
class ScenarioResolver
{
    public const SETTING_KEY = 'mock_scenario';

    /**
     * @param  list<string>  $scenarios  The scenarios of the queue; the first is the default.
     */
    public function resolve(AiJobType $jobType, ?string $vesselName, array $scenarios): string
    {
        $tag = $this->tag($vesselName);

        if ($tag !== null && $this->known($jobType, $tag, $scenarios, 'vessel tag', 'info')) {
            return $tag;
        }

        $configured = $this->setting()[$jobType->queue()] ?? null;

        if (is_string($configured) && $this->known($jobType, $configured, $scenarios, 'port setting', 'warning')) {
            return $configured;
        }

        return $scenarios[0];
    }

    private function tag(?string $vesselName): ?string
    {
        return $vesselName !== null && preg_match('/\[MOCK:([A-Z0-9_]+)\]/', $vesselName, $match) === 1 ? $match[1] : null;
    }

    /**
     * A tag can name a scenario of another queue, so for a tag the log is only informational (CT-19 §2 rule 1).
     *
     * @param  list<string>  $scenarios
     * @param  'info'|'warning'  $level
     */
    private function known(AiJobType $jobType, string $name, array $scenarios, string $source, string $level): bool
    {
        if (in_array($name, $scenarios, true)) {
            return true;
        }

        Log::log($level, "Mock scenario {$name} of the {$source} is not a scenario of this queue; it is ignored.", ['queue' => $jobType->queue()]);

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function setting(): array
    {
        $value = DB::table('port_settings')->where('setting_key', self::SETTING_KEY)->value('setting_value');

        if (! is_string($value)) {
            return [];
        }

        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Log::warning('The mock_scenario port setting is not valid JSON; it is ignored.');

            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
