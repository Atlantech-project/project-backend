<?php

namespace App\Modules\Execution\Http\Requests;

use App\Modules\Execution\Services\SyncToken;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Query string of `GET /api/v1/sync/changes`: `since`, the token of the last saved answer.
 */
class SyncChangesRequest extends FormRequest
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
            'since' => ['sometimes', 'string', 'max:200', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && SyncToken::read($value) === null) {
                    $fail('errors.sync.token')->translate();
                }
            }],
        ];
    }

    public function since(): ?CarbonImmutable
    {
        $token = $this->validated('since');

        return $token === null ? null : SyncToken::read($token);
    }
}
