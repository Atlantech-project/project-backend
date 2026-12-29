<?php

use App\Modules\AiBridge\Enums\ChangedResourceType;
use App\Modules\AiBridge\Messages\Part2Trigger;

/*
 * P4-K1 (Q9): a trigger the C-02 schema would refuse is refused where it is made. Later it would leave a solve QUEUED
 * forever, and no other solve of the port could start.
 */

it('refuses a trigger the C-02 schema would refuse', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'no request' => [fn () => Part2Trigger::newRequest([])],
    'the same request twice' => [fn () => Part2Trigger::newRequest([1548, 1548])],
    'a request id below 1' => [fn () => Part2Trigger::newRequest([0])],
    'no changed resource' => [fn () => Part2Trigger::resourceChange([1550], [])],
    'a changed resource id below 1' => [fn () => Part2Trigger::resourceChange([1550], [['type' => ChangedResourceType::Tug, 'id' => 0]])],
    'a user id below 1' => [fn () => Part2Trigger::manual([1548], 0)],
    'a plan id below 1' => [fn () => Part2Trigger::replan(1540, 0)],
    'a note over 500 characters' => [fn () => Part2Trigger::manual([1548], 41, str_repeat('س', 501))],
]);

it('accepts a note of 500 characters', function () {
    expect(Part2Trigger::manual([1548], 41, str_repeat('س', 500))->contextNote)->toHaveLength(500);
});
