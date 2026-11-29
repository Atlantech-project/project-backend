<?php

use App\Modules\MasterData\Support\ImoNumber;

/**
 * P3-G1: the IMO number is seven digits whose last digit is the check digit.
 */
it('accepts a number whose check digit matches', function (string $imoNumber) {
    expect(ImoNumber::isValid($imoNumber))->toBeTrue();
})->with([
    '9074729',
    '9176187',
    'check digit 0' => '1000100',
]);

it('refuses a number that is not seven digits with a matching check digit', function (string $imoNumber) {
    expect(ImoNumber::isValid($imoNumber))->toBeFalse();
})->with([
    'wrong check digit' => '9074728',
    'two digits swapped' => '9704729',
    'six digits' => '907472',
    'eight digits' => '90747290',
    'IMO prefix' => 'IMO 9074729',
    'a letter' => '907472A',
    'surrounding space' => ' 9074729',
    'trailing newline' => "9074729\n",
    'empty' => '',
]);
