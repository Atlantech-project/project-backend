<?php

namespace Database\Seeders;

use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\ConstraintType;
use App\Modules\MasterData\Models\EquipmentCategory;
use App\Modules\MasterData\Models\MlModel;
use App\Modules\MasterData\Models\MlModelVersion;
use App\Modules\MasterData\Models\SafetyConstraint;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\Recommendation\Models\ObjectiveTerm;
use App\Modules\Recommendation\Models\RationaleTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Loads the AI Team's `seed-spec.json` (CT-18, P2-F9), a copy of PortHub `contracts/ai/seed-spec.json`, with the CT-18
 * section 3 rules. An empty section seeds nothing; a section added in a later minor version is picked up as it comes.
 *
 * - `constraint_types`, `objective_terms`, `ml_models`: upsert by `code` / `model_key`.
 * - `rationale_templates`: a new text is a new row with `version + 1`, the old row gets `is_active = 0`; never edited.
 * - `ml_model_versions`: inserted when `(model_key, version_no)` is missing.
 * - `safety_constraints`: inserted, from the seed time and open-ended, when no active row has the same type and scope
 *   (the five scope columns, null = null; P2-F5).
 * - `port_settings` (AI keys): `PortSettingsSeeder` rules.
 */
class AiSeedSpecSeeder extends Seeder
{
    public const string FILE = 'seeders/data/seed-spec.json';

    public function run(?string $specPath = null): void
    {
        $path = $specPath ?? database_path(self::FILE);
        /** @var array<string, list<array<string, mixed>>> $spec */
        $spec = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($spec): void {
            foreach ($spec['constraint_types'] ?? [] as $row) {
                ConstraintType::query()->updateOrCreate(['code' => $row['code']], $row);
            }

            foreach ($spec['objective_terms'] ?? [] as $row) {
                ObjectiveTerm::query()->updateOrCreate(['code' => $row['code']], $row);
            }

            foreach ($spec['ml_models'] ?? [] as $row) {
                MlModel::query()->updateOrCreate(['model_key' => $row['model_key']], $row);
            }

            $this->seedRationaleTemplates($spec['rationale_templates'] ?? []);
            $this->seedModelVersions($spec['ml_model_versions'] ?? []);
            $this->seedSafetyConstraints($spec['safety_constraints'] ?? []);
        });

        $this->callWith(PortSettingsSeeder::class, ['specPath' => $path]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function seedRationaleTemplates(array $rows): void
    {
        foreach ($rows as $row) {
            $latest = RationaleTemplate::query()->where('code', $row['code'])->orderByDesc('version')->first();

            $stored = RationaleTemplate::query()->where('code', $row['code'])->where('version', (int) $row['version'])
                ->where('template_text', $row['template_text'])->exists();

            if ($stored || $latest?->template_text === $row['template_text']) {
                continue;
            }

            RationaleTemplate::query()->where('code', $row['code'])->update(['is_active' => false]);
            RationaleTemplate::query()->create([
                'code' => $row['code'],
                'version' => $latest === null ? (int) $row['version'] : $latest->version + 1,
                'template_text' => $row['template_text'],
                'is_active' => true,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function seedModelVersions(array $rows): void
    {
        foreach ($rows as $row) {
            $model = MlModel::query()->where('model_key', $row['model_key'])->firstOrFail();

            MlModelVersion::query()->firstOrCreate(
                ['ml_model_id' => $model->id, 'version_no' => $row['version_no']],
                collect($row)->except(['model_key', 'version_no'])->all(),
            );
        }
    }

    /**
     * References between sections use codes, never ids (CT-18 section 2).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function seedSafetyConstraints(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $now = now()->startOfSecond();
        $actorId = (int) DB::table('users')->orderBy('id')->value('id');

        foreach ($rows as $row) {
            $scope = [
                'constraint_type_id' => ConstraintType::query()->where('code', $row['constraint_type_code'])->value('id'),
                'terminal_id' => isset($row['terminal']) ? Terminal::query()->where('code', $row['terminal'])->value('id') : null,
                'berth_id' => isset($row['berth']) ? Berth::query()->where('code', $row['berth'])->value('id') : null,
                'vessel_type_id' => isset($row['vessel_type_code']) ? VesselType::query()->where('code', $row['vessel_type_code'])->value('id') : null,
                'imdg_class' => $row['imdg_class'] ?? null,
                'equipment_category_id' => isset($row['equipment_category_code']) ? EquipmentCategory::query()->where('code', $row['equipment_category_code'])->value('id') : null,
            ];

            $active = SafetyConstraint::query()
                ->where($scope)
                ->where(fn ($open) => $open->whereNull('active_to')->orWhere('active_to', '>', $now))
                ->exists();

            if (! $active) {
                SafetyConstraint::query()->create([...$scope, 'value' => $row['value'], 'created_by' => $actorId, 'active_from' => $now, 'active_to' => null]);
            }
        }
    }
}
