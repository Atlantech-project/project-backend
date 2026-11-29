<?php

namespace App\Modules\MasterData\Support;

/**
 * `vessels.imo_number`: seven digits without the "IMO" prefix (P3-G1 Q1). The seventh digit is the check digit: the last
 * digit of the sum of the first six digits multiplied by 7, 6, 5, 4, 3 and 2.
 *
 * Not a ValidationRule: ProblemRenderer turns a custom rule object into the generic `errors.validation_failed`, so a
 * Form Request calls this from `after()` and adds `errors.vessels.imo_check_digit` itself.
 */
final class ImoNumber
{
    private const array WEIGHTS = [7, 6, 5, 4, 3, 2];

    public static function isValid(string $imoNumber): bool
    {
        if (preg_match('/\A[0-9]{7}\z/', $imoNumber) !== 1) {
            return false;
        }

        $sum = 0;

        foreach (self::WEIGHTS as $position => $weight) {
            $sum += (int) $imoNumber[$position] * $weight;
        }

        return $sum % 10 === (int) $imoNumber[6];
    }
}
