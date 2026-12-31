<?php

namespace App\Modules\Plan\Http\Requests;

use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Shared\Http\Pagination\PageRequest;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query string of `GET /api/v1/operational-plans` (P-39): page, `status`, `terminal_id` (scope checked by
 * `TerminalScope::authorize`), `vessel_id`, the text search `q` (IMO number or vessel name) and the period
 * `planned_from` / `planned_to` (both included, with `Z` or an offset).
 */
class OperationalPlanIndexRequest extends FormRequest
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
            'status' => ['sometimes', 'string', Rule::enum(OperationalPlanStatus::class)],
            'terminal_id' => ['sometimes', 'integer', 'min:1'],
            'vessel_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'string', 'min:1', 'max:120'],
            'planned_from' => ['sometimes', ...ZonedDateTime::rules()],
            'planned_to' => ['sometimes', ...ZonedDateTime::rules(), ...($this->has('planned_from') ? ['after_or_equal:planned_from'] : [])],
        ];
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
