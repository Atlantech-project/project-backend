<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\Recommendation\Models\RationaleTemplate;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\Log;

/**
 * The rationale of an option: the fixed template the worker chose, filled with the values it wrote (CT-18, FR-RC-08).
 * Nothing is generated: a template that cannot be filled completely gives no text.
 */
class RationaleRenderer
{
    /** Stored in UTC, shown in port local time. */
    private const array TIME_PLACEHOLDERS = ['etb', 'window_start', 'window_end'];

    private const string ISO_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})?$/';

    /**
     * @param  array<string, mixed>|null  $params
     */
    public static function render(?RationaleTemplate $template, ?array $params, string $timezone): ?string
    {
        if ($template === null) {
            return null;
        }

        $missing = [];

        $text = preg_replace_callback('/\{([a-z_]+)\}/', function (array $match) use ($params, $timezone, &$missing): string {
            [$placeholder, $name] = $match;
            $value = $params[$name] ?? null;

            if (! is_scalar($value) || is_bool($value) || trim((string) $value) === '') {
                $missing[] = $name;

                return $placeholder;
            }

            if (! in_array($name, self::TIME_PLACEHOLDERS, true)) {
                return (string) $value;
            }

            if (preg_match(self::ISO_TIME, (string) $value) !== 1) {
                $missing[] = $name;

                return $placeholder;
            }

            try {
                return CarbonImmutable::parse((string) $value, 'UTC')->setTimezone($timezone)->format('Y-m-d H:i');
            } catch (InvalidFormatException) {
                $missing[] = $name;

                return $placeholder;
            }
        }, $template->template_text);

        if ($missing !== []) {
            Log::warning('A rationale template could not be filled.', ['rationale_template_id' => $template->id, 'placeholders' => $missing]);

            return null;
        }

        return $text;
    }
}
