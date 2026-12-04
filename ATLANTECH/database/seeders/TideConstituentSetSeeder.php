<?php

namespace Database\Seeders;

use App\Modules\Environment\Models\TideConstituent;
use App\Modules\Environment\Models\TideConstituentSet;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The port's tide constituent set from `database/seeders/data/tide-constituent-set.json`, the file the AI Team
 * delivers with AI-021 (P2-F5, Q9). Nothing is seeded until the file exists. A set is inserted inactive, with its
 * constituents; the Marine Safety Officer activates it on P-59 (DEC-38), where the datum is checked. A set that
 * already exists (same `version_label`) is never changed, so a second run changes nothing.
 *
 * File shape: `{"version_label", "datum_reference", "valid_from": "YYYY-MM-DD", "constituents": [{"constituent_code",
 * "amplitude" (m, >= 0), "phase_lag" (degrees, 0 to < 360), "speed_deg_per_hour" (> 0)}]}`.
 */
class TideConstituentSetSeeder extends Seeder
{
    public const string FILE = 'seeders/data/tide-constituent-set.json';

    public function run(): void
    {
        $path = database_path(self::FILE);

        if (is_file($path)) {
            self::load($path);
        }
    }

    /**
     * Insert the set in the file and its constituents, unless a set with the same label exists.
     *
     * @throws InvalidArgumentException When the file does not have the shape above.
     */
    public static function load(string $path): TideConstituentSet
    {
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertShape($data, $path);

        return DB::transaction(function () use ($data): TideConstituentSet {
            $set = TideConstituentSet::query()->firstOrCreate(
                ['version_label' => $data['version_label']],
                ['datum_reference' => $data['datum_reference'], 'valid_from' => $data['valid_from'], 'is_active' => false],
            );

            if ($set->wasRecentlyCreated) {
                foreach ($data['constituents'] as $row) {
                    TideConstituent::query()->create([
                        'constituent_set_id' => $set->id,
                        'constituent_code' => $row['constituent_code'],
                        'amplitude' => $row['amplitude'],
                        'phase_lag' => $row['phase_lag'],
                        'speed_deg_per_hour' => $row['speed_deg_per_hour'],
                    ]);
                }
            }

            return $set;
        });
    }

    /**
     * The columns' limits (`varchar(40)`, `varchar(10)`, `chk_tc_values`), checked before anything is written.
     */
    private static function assertShape(mixed $data, string $path): void
    {
        $valid = is_array($data)
            && is_string($data['version_label'] ?? null) && $data['version_label'] !== '' && strlen($data['version_label']) <= 40
            && is_string($data['datum_reference'] ?? null) && $data['datum_reference'] !== '' && strlen($data['datum_reference']) <= 40
            && is_string($data['valid_from'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['valid_from']) === 1
            && is_array($data['constituents'] ?? null) && $data['constituents'] !== [];

        $codes = [];

        foreach ($valid ? $data['constituents'] : [] as $row) {
            $code = $row['constituent_code'] ?? null;
            $valid = $valid
                && is_string($code) && $code !== '' && strlen($code) <= 10 && ! in_array($code, $codes, true)
                && is_numeric($row['amplitude'] ?? null) && $row['amplitude'] >= 0
                && is_numeric($row['phase_lag'] ?? null) && $row['phase_lag'] >= 0 && $row['phase_lag'] < 360
                && is_numeric($row['speed_deg_per_hour'] ?? null) && $row['speed_deg_per_hour'] > 0;
            $codes[] = $code;
        }

        if (! $valid) {
            throw new InvalidArgumentException("The tide constituent set file {$path} does not have the expected shape.");
        }
    }
}
