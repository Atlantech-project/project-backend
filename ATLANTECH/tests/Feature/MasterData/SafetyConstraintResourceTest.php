<?php

use App\Modules\Environment\Http\Resources\TideConstituentSetResource;
use App\Modules\Environment\Models\TideConstituent;
use App\Modules\Environment\Models\TideConstituentSet;
use App\Modules\MasterData\Enums\ConstraintTypeUnit;
use App\Modules\MasterData\Http\Resources\SafetyConstraintResource;
use App\Modules\MasterData\Models\ConstraintType;
use App\Modules\MasterData\Models\SafetyConstraint;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
});

/**
 * P2-F5 resources: the shape P-59 reads, with the computed `state` and `version` for the 409 check.
 */
it('renders a safety constraint with its type, a numeric value, its state and its version', function () {
    $this->travelTo('2026-12-10 12:00:00');
    $type = ConstraintType::factory()->create(['unit' => ConstraintTypeUnit::Knots]);
    $constraint = SafetyConstraint::factory()->create([
        'constraint_type_id' => $type->id,
        'value' => 25.5,
        'active_from' => '2026-12-11 00:00:00',
        'active_to' => null,
    ]);

    $data = (new SafetyConstraintResource($constraint->fresh()->load('constraintType')))->resolve(Request::create('/'));
    $bare = (new SafetyConstraintResource($constraint->fresh()))->resolve(Request::create('/'));

    expect($data['value'])->toBe(25.5)
        ->and($data['state']->value)->toBe('UPCOMING')
        ->and($data['terminal_id'])->toBeNull()
        ->and($data['active_to'])->toBeNull()
        ->and($data['constraint_type']['code'])->toBe($type->code)
        ->and($data['version'])->toBe(VersionToken::of($constraint->fresh()))
        ->and($bare)->not->toHaveKey('constraint_type');
});

it('renders a tide set with its constituent count and no version', function () {
    $set = TideConstituentSet::factory()->create(['datum_reference' => 'LAT', 'valid_from' => '2026-01-01']);
    TideConstituent::factory()->count(2)->sequence(['constituent_code' => 'M2'], ['constituent_code' => 'S2'])
        ->create(['constituent_set_id' => $set->id]);

    $data = (new TideConstituentSetResource(TideConstituentSet::query()->withCount('tideConstituentsByConstituentSet')->find($set->id)))
        ->resolve(Request::create('/'));

    expect($data)->toMatchArray([
        'datum_reference' => 'LAT',
        'valid_from' => '2026-01-01',
        'is_active' => false,
        'constituents_count' => 2,
    ])->and($data)->not->toHaveKey('version');
});
