<?php

namespace App\Modules\MasterData\Http\Requests;

use App\Modules\MasterData\Enums\SafetyConstraintState;
use App\Modules\Shared\Http\Pagination\PageRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query string of `GET /api/v1/safety-constraints` (P2-F5, P-59): page, `state` (ACTIVE / UPCOMING / EXPIRED, computed
 * from the period), `constraint_type_id`, `terminal_id` (scope checked by `TerminalScope::authorize`) and `berth_id`.
 */
class SafetyConstraintIndexRequest extends FormRequest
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
            ...PageRequest::rules(),
            'state' => ['sometimes', 'string', Rule::enum(SafetyConstraintState::class)],
            'constraint_type_id' => ['sometimes', 'integer', 'min:1'],
            'terminal_id' => ['sometimes', 'integer', 'min:1'],
            'berth_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
