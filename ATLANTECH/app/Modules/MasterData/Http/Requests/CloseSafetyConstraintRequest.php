<?php

namespace App\Modules\MasterData\Http\Requests;

use App\Modules\Shared\Http\Validation\ZonedDateTime;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of `POST /api/v1/safety-constraints/{safetyConstraint}/close` (P2-F5): the constraint's `version` and an optional
 * `active_to` (now when left out). There is no delete (FR-GL-03): an ACTIVE constraint ends by closing it.
 */
class CloseSafetyConstraintRequest extends FormRequest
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
            'active_to' => ['sometimes', ...ZonedDateTime::rules()],
            'version' => VersionToken::rules(),
        ];
    }
}
