<?php

namespace App\Modules\Baplie\Http\Requests;

use App\Modules\Baplie\Enums\BaplieFileParseStatus;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Shared\Http\Pagination\PageRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query string of `GET /api/v1/baplie-files` (P3-H4, P-31): page and the filters `berthing_request_id`, `vessel_id`,
 * `status` and `parse_status`.
 */
class BaplieFileIndexRequest extends FormRequest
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
            'berthing_request_id' => ['sometimes', 'integer', 'min:1'],
            'vessel_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'string', Rule::enum(BaplieFileStatus::class)],
            'parse_status' => ['sometimes', 'string', Rule::enum(BaplieFileParseStatus::class)],
        ];
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
