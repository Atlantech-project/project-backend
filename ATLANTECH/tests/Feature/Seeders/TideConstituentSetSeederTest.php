<?php

use App\Modules\Environment\Models\TideConstituent;
use App\Modules\Environment\Models\TideConstituentSet;
use Database\Seeders\DemoTideSetSeeder;
use Database\Seeders\TideConstituentSetSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
});

/**
 * P2-F5 Q9: a tide set file is loaded inactive with its constituents; a second run changes nothing; a bad file fails.
 */
function writeTideSetFile(array $data): string
{
    $path = tempnam(sys_get_temp_dir(), 'tide').'.json';
    file_put_contents($path, json_encode($data));

    return $path;
}

it('loads the demo set inactive, with its five constituents, and a second run changes nothing', function () {
    config(['seeding.demo_port' => true]);

    $this->seed(DemoTideSetSeeder::class);
    $this->seed(DemoTideSetSeeder::class);

    $set = TideConstituentSet::query()->where('version_label', 'DEMO-DAMIETTA-LAT')->sole();

    expect($set->is_active)->toBeFalse()
        ->and($set->datum_reference)->toBe('LAT')
        ->and(TideConstituent::query()->where('constituent_set_id', $set->id)->pluck('constituent_code')->sort()->values()->all())
        ->toBe(['K1', 'M2', 'N2', 'O1', 'S2']);
});

it('refuses the demo set when demo seeding is off', function () {
    config(['seeding.demo_port' => false]);

    $this->seed(DemoTideSetSeeder::class);
})->throws(RuntimeException::class);

it('seeds nothing while the AI Team file is missing', function () {
    expect(is_file(database_path(TideConstituentSetSeeder::FILE)))->toBeFalse();

    $before = TideConstituentSet::query()->count();
    $this->seed(TideConstituentSetSeeder::class);

    expect(TideConstituentSet::query()->count())->toBe($before);
});

it('keeps an existing set as it is when the file is loaded again', function () {
    $file = ['version_label' => 'AI-021-V1', 'datum_reference' => 'LAT', 'valid_from' => '2026-01-01', 'constituents' => [
        ['constituent_code' => 'M2', 'amplitude' => 0.2, 'phase_lag' => 10, 'speed_deg_per_hour' => 28.984104],
    ]];
    $set = TideConstituentSetSeeder::load(writeTideSetFile($file));
    $set->forceFill(['is_active' => true])->save();

    $file['datum_reference'] = 'MSL';
    TideConstituentSetSeeder::load(writeTideSetFile($file));

    expect($set->fresh()->datum_reference)->toBe('LAT')
        ->and($set->fresh()->is_active)->toBeTrue()
        ->and(TideConstituent::query()->where('constituent_set_id', $set->id)->count())->toBe(1);
});

it('refuses a file that breaks the column limits, writing nothing', function (array $change) {
    $file = array_replace(['version_label' => 'BAD-1', 'datum_reference' => 'LAT', 'valid_from' => '2026-01-01', 'constituents' => [
        ['constituent_code' => 'M2', 'amplitude' => 0.2, 'phase_lag' => 10, 'speed_deg_per_hour' => 28.98],
    ]], $change);

    expect(fn () => TideConstituentSetSeeder::load(writeTideSetFile($file)))->toThrow(InvalidArgumentException::class)
        ->and(TideConstituentSet::query()->where('version_label', $file['version_label'])->exists())->toBeFalse();
})->with([
    'no constituents' => [['constituents' => []]],
    'empty datum' => [['datum_reference' => '']],
    'bad date' => [['valid_from' => '01/01/2026']],
    'phase 360' => [['constituents' => [['constituent_code' => 'M2', 'amplitude' => 0.2, 'phase_lag' => 360, 'speed_deg_per_hour' => 28.98]]]],
    'speed 0' => [['constituents' => [['constituent_code' => 'M2', 'amplitude' => 0.2, 'phase_lag' => 0, 'speed_deg_per_hour' => 0]]]],
    'same code twice' => [['constituents' => [
        ['constituent_code' => 'M2', 'amplitude' => 0.2, 'phase_lag' => 0, 'speed_deg_per_hour' => 28.98],
        ['constituent_code' => 'M2', 'amplitude' => 0.1, 'phase_lag' => 0, 'speed_deg_per_hour' => 28.98],
    ]]],
]);
