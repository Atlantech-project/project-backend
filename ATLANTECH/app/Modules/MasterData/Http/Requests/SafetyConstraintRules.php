<?php

namespace App\Modules\MasterData\Http\Requests;

use App\Modules\MasterData\Enums\ConstraintTypeUnit;
use App\Modules\Shared\Http\Validation\ZonedDateTime;

/**
 * The fields of a safety constraint shared by create and update (P2-F5, FR-MD-14): the scope columns (all optional,
 * null = not narrowed), `value` DECIMAL(12,3) in the type's unit, and the UTC period `[active_from, active_to)`
 * (`chk_sc_period`). The type is fixed after creation and `created_by` is always the actor.
 */
final class SafetyConstraintRules
{
    /**
     * Largest value `decimal(12,3)` holds.
     */
    public const string MAX_VALUE = '999999999.999';

    /**
     * @param  bool  $required  True on create; on update every field is optional.
     * @param  bool  $hasActiveFrom  Whether the body sends `active_from`, so `active_to` is compared with it here; on an
     *                               update that sends only `active_to`, the service compares it with the stored start.
     * @return array<string, list<mixed>>
     */
    public static function fields(bool $required, bool $hasActiveFrom): array
    {
        $presence = $required ? 'required' : 'sometimes';
        $activeTo = ['sometimes', 'nullable', ...ZonedDateTime::rules()];

        if ($hasActiveFrom) {
            $activeTo[] = 'after:active_from';
        }

        return [
            'terminal_id' => ['sometimes', 'nullable', 'integer', 'exists:terminals,id'],
            'berth_id' => ['sometimes', 'nullable', 'integer', 'exists:berths,id'],
            'vessel_type_id' => ['sometimes', 'nullable', 'integer', 'exists:vessel_types,id'],
            'imdg_class' => ['sometimes', 'nullable', 'string', 'max:3', 'exists:imdg_classes,code'],
            'equipment_category_id' => ['sometimes', 'nullable', 'integer', 'exists:equipment_categories,id'],
            'value' => [$presence, 'required', 'numeric', 'decimal:0,3', 'min:0', 'max:'.self::MAX_VALUE],
            'active_from' => [$presence, 'required', ...ZonedDateTime::rules()],
            'active_to' => $activeTo,
            'created_by' => ['prohibited'],
        ];
    }

    /**
     * The message key when `value` is outside the range of its unit (Q7): `PERCENT` at most 100, `DEGREES` below 360;
     * the other units only have `min:0` and the column limit. Null when the value fits.
     */
    public static function unitRangeError(ConstraintTypeUnit $unit, float $value): ?string
    {
        return match (true) {
            $unit === ConstraintTypeUnit::Percent && $value > 100 => 'errors.safety_constraints.percent_range',
            $unit === ConstraintTypeUnit::Degrees && $value >= 360 => 'errors.safety_constraints.degrees_range',
            default => null,
        };
    }
}
