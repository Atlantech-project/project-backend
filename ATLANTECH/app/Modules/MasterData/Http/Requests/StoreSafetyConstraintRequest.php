<?php

namespace App\Modules\MasterData\Http\Requests;

use App\Modules\MasterData\Models\ConstraintType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Body of `POST /api/v1/safety-constraints` (P2-F5, P-59). A scope field left out or null does not narrow the
 * constraint (no terminal = port-wide); `active_to` left out or null leaves the period open. The berth-terminal pair,
 * the inactive terminal and the overlap are checked by `SafetyConstraintService`, which reads other rows.
 */
class StoreSafetyConstraintRequest extends FormRequest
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
            'constraint_type_id' => ['required', 'integer', 'exists:constraint_types,id'],
            ...SafetyConstraintRules::fields(required: true, hasActiveFrom: true),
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
        if ($validator->errors()->hasAny(['constraint_type_id', 'value'])) {
            return;
        }

        $type = ConstraintType::query()->findOrFail($this->integer('constraint_type_id'));
        $error = SafetyConstraintRules::unitRangeError($type->unit, (float) $this->input('value'));

        if ($error !== null) {
            $validator->errors()->add('value', $error);
        }
    }
}
