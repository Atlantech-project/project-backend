<?php

namespace App\Modules\Plan\Http\Requests;

use App\Modules\Shared\Support\VersionToken;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of `POST /api/v1/berthing-requests/{id}/recommendation/confirm` (P4-L1). `version` is the recommendation's, not the
 * request's. Whether the option belongs to that version is checked under the locks, by `PlanConfirmation`.
 */
class ConfirmPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'version' => VersionToken::rules(),
            'recommendation_option_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
