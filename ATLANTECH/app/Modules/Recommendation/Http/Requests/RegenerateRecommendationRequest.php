<?php

namespace App\Modules\Recommendation\Http\Requests;

use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of `POST /api/v1/berthing-requests/{id}/recommendation/regenerate` (P4-K3). `version` is the recommendation's, not
 * the request's; it must be sent, as null when the request has no recommendation yet.
 */
class RegenerateRecommendationRequest extends FormRequest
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
            'version' => ['present', 'nullable', 'string', 'regex:'.VersionToken::PATTERN],
            'context_note' => ['sometimes', 'nullable', 'string', 'max:'.Part2Trigger::CONTEXT_NOTE_MAX_LENGTH],
        ];
    }
}
