<?php

use App\Modules\Access\Models\User;
use App\Modules\MasterData\Models\ConstraintType;
use App\Modules\MasterData\Models\MlModel;
use App\Modules\MasterData\Models\MlModelVersion;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\MasterData\Models\SafetyConstraint;
use App\Modules\Recommendation\Models\ObjectiveTerm;
use App\Modules\Recommendation\Models\RationaleTemplate;
use Database\Seeders\AiSeedSpecSeeder;
use Illuminate\Support\Facades\DB;

/*
 * P2-F9: the AI Team's seed-spec.json (CT-18) is loaded with the section 3 rules; an empty section seeds nothing and a
 * second run changes nothing. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function writeSeedSpec(array $spec): string
{
    $path = tempnam(sys_get_temp_dir(), 'spec').'.json';
    file_put_contents($path, json_encode($spec));

    return $path;
}

it('seeds the published 1.0 file: constraint types, objective terms, models and AI settings', function () {
    $this->seed(AiSeedSpecSeeder::class);
    $this->seed(AiSeedSpecSeeder::class);

    expect(ConstraintType::query()->whereIn('code', ['MAX_WIND_KN', 'MIN_UKC_M', 'MAX_WAVE_HEIGHT_M'])->count())->toBe(3)
        ->and(ConstraintType::query()->where('code', 'MIN_UKC_M')->sole()->comparator->value)->toBe('MIN_REQUIRED')
        ->and(ObjectiveTerm::query()->whereIn('code', ['WAITING_TIME', 'RESOURCE_COST'])->count())->toBe(2)
        ->and(MlModel::query()->count())->toBeGreaterThanOrEqual(3)
        ->and(PortSetting::query()->where('setting_key', 'solver_time_limit_seconds')->sole()->setting_value)->toBe('10');
});

it('applies the CT-18 rules to templates, model versions and port-wide safety defaults', function () {
    User::factory()->create();
    $spec = [
        'constraint_types' => [['code' => 'ZZ_WIND', 'category' => 'ENVIRONMENTAL', 'unit' => 'KNOTS', 'comparator' => 'MAX_ALLOWED', 'is_hard_safety_limit' => true, 'description' => 'Test']],
        'safety_constraints' => [['constraint_type_code' => 'ZZ_WIND', 'value' => 25.0, 'terminal' => null, 'berth' => null, 'vessel_type_code' => null, 'imdg_class' => null, 'equipment_category_code' => null]],
        'rationale_templates' => [['code' => 'ZZ_TPL', 'version' => 1, 'template_text' => 'First text.']],
        'ml_models' => [['model_key' => 'M2_SERVICE_TIME', 'algorithm_family' => 'GRADIENT_BOOSTING', 'description' => 'Test']],
        'ml_model_versions' => [['model_key' => 'M2_SERVICE_TIME', 'version_no' => 1, 'status' => 'CHAMPION', 'artifact_path' => 'models/m2/v1.joblib', 'trained_at' => '2026-11-01 00:00:00', 'deployed_at' => '2026-11-01 00:00:00', 'hyperparameters' => []]],
        'port_settings' => [],
    ];

    app(AiSeedSpecSeeder::class)->run(writeSeedSpec($spec));
    $spec['rationale_templates'][0]['template_text'] = 'Second text.';
    $spec['safety_constraints'][0]['value'] = 15.0;
    app(AiSeedSpecSeeder::class)->run(writeSeedSpec($spec));

    $templates = RationaleTemplate::query()->where('code', 'ZZ_TPL')->orderBy('version')->get();
    $type = ConstraintType::query()->where('code', 'ZZ_WIND')->sole();

    expect($templates->map(fn ($t) => [$t->version, $t->is_active])->all())->toBe([[1, false], [2, true]])
        ->and(MlModelVersion::query()->where('version_no', 1)->count())->toBe(1)
        ->and(SafetyConstraint::query()->where('constraint_type_id', $type->id)->pluck('value')->map(fn ($v) => (float) $v)->all())->toBe([25.0]);
});

it('accepts empty sections', function () {
    $before = ConstraintType::query()->count();

    app(AiSeedSpecSeeder::class)->run(writeSeedSpec(['constraint_types' => [], 'safety_constraints' => [], 'port_settings' => []]));

    expect(ConstraintType::query()->count())->toBe($before);
});

it('seeds the published BERTH templates once, with the newest BERTH_FIFO text active', function () {
    $this->seed(AiSeedSpecSeeder::class);
    $this->seed(AiSeedSpecSeeder::class);

    $templates = RationaleTemplate::query()->where('code', 'like', 'BERTH\_%')->get();

    expect($templates)->toHaveCount(7)
        ->and($templates->where('is_active', true)->pluck('code')->sort()->values()->all())->toBe(['BERTH_ALT_RESOURCES', 'BERTH_ALT_WAIT', 'BERTH_BEST_NO_WAIT', 'BERTH_BEST_WAIT', 'BERTH_FIFO', 'BERTH_REPLAN'])
        ->and($templates->where('code', 'BERTH_FIFO')->where('is_active', true)->sole()->version)->toBe(2);
});
