<?php

namespace App\Modules\Recommendation\Http\Requests;

use App\Modules\Shared\Support\VersionToken;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of `POST /api/v1/entry-window-proposals/{id}/confirm` (P4-J3). `version` is the proposal's.
 */
class ConfirmEntryWindowRequest extends FormRequest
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
            'window_id' => ['required', 'integer', 'exists:feasible_windows,id'],
            'version' => VersionToken::rules(),
        ];
    }
}
