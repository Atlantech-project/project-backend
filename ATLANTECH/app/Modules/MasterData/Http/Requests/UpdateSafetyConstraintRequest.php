<?php

namespace App\Modules\MasterData\Http\Requests;

use App\Modules\MasterData\Models\SafetyConstraint;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Body of `PUT /api/v1/safety-constraints/{safetyConstraint}` (P2-F5): every field optional (a field that is not sent
 * keeps its value), with the constraint's `version`. The type is fixed. Which fields may change depends on the
 * period's state (UPCOMING: all; ACTIVE: only `active_to`; EXPIRED: none): `SafetyConstraintService` checks it.
 */
class UpdateSafetyConstraintRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'constraint_type_id' => ['prohibited'],
            ...SafetyConstraintRules::fields(required: false, hasActiveFrom: $this->has('active_from')),
            'version' => VersionToken::rules(),
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [$this->checkValueFitsUnit(...)];
    }

    private function checkValueFitsUnit(Validator $validator): void
    {
        $constraint = $this->route('safetyConstraint');

        if (! $this->has('value') || $validator->errors()->has('value') || ! $constraint instanceof SafetyConstraint) {
            return;
        }

        $error = SafetyConstraintRules::unitRangeError($constraint->constraintType->unit, (float) $this->input('value'));

        if ($error !== null) {
            $validator->errors()->add('value', $error);
        }
    }
}
