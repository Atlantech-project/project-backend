<?php

use App\Modules\Access\Enums\Role;
use App\Modules\AiBridge\Enums\ChangedResourceType;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use Illuminate\Support\Facades\DB;

/*
 * P4-K1: a trigger comes back from `part2_held_triggers` exactly as it was received (CT-10).
 * Foreign-key checks are off, as in ModelLayerTest, so the plan of the REPLAN case needs no recommendation behind it.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::disconnect();
});

it('gives back the trigger it stored', function (Closure $make) {
    $trigger = $make();
    $held = Part2HeldTrigger::fromTrigger($trigger);
    $held->save();

    expect($held->fresh()->toTrigger($trigger->berthingRequestIds))->toEqual($trigger);
})->with([
    'NEW_REQUEST' => [fn () => Part2Trigger::newRequest([1560, 1561])],
    'MANUAL' => [fn () => Part2Trigger::manual([1548], makeUserWithRole(Role::PortStaff)->id, 'بعد تحديث الشحنة')],
    'MANUAL without a note' => [fn () => Part2Trigger::manual([1548], makeUserWithRole(Role::PortStaff)->id)],
    'RESOURCE_CHANGE' => [fn () => Part2Trigger::resourceChange([1550, 1553], [
        ['type' => ChangedResourceType::Tug, 'id' => 7], ['type' => ChangedResourceType::Berth, 'id' => 12],
    ])],
    'REPLAN' => [fn () => Part2Trigger::replan(1540, 311)],
]);

it('gives back only the requests that may still be sent', function () {
    $held = Part2HeldTrigger::fromTrigger(Part2Trigger::newRequest([1560, 1561]));
    $held->save();

    expect($held->fresh()->toTrigger([1561])->berthingRequestIds)->toBe([1561]);
});
