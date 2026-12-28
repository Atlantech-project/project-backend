<?php

namespace App\Modules\Recommendation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Query string of `GET /api/v1/berthing-requests/{id}/recommendation` (P4-K2): `version_no` asks for an older version.
 */
class RecommendationShowRequest extends FormRequest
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
            'version_no' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function versionNo(): ?int
    {
        return $this->filled('version_no') ? $this->integer('version_no') : null;
    }
}
