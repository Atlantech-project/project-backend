<?php

namespace App\Modules\Dispatch\Http\Requests;

use App\Modules\Shared\Http\Pagination\PageRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query of `GET /api/v1/terminals/{terminal}/operations-tasks` (P5-M4).
 */
class YardTaskIndexRequest extends FormRequest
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
            'state' => ['sometimes', 'string', Rule::in(['open', 'done'])],
            'supervisor_user_id' => ['sometimes', 'integer', 'min:1'],
            'unassigned' => ['sometimes', 'boolean'],
        ];
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
