<?php

namespace App\Modules\Access\Http\Requests;

use App\Modules\Access\Enums\Role;
use App\Modules\Shared\Http\Pagination\PageRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query string of `GET /api/v1/users` (P2-E1, P-23): page, `is_active`, the text search `q` (name or username),
 * and the active role's `role` and `terminal_id`.
 */
class UserIndexRequest extends FormRequest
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
            'is_active' => ['sometimes', 'boolean'],
            'role' => ['sometimes', 'string', Rule::enum(Role::class)],
            'terminal_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'string', 'min:1', 'max:100'],
        ];
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
