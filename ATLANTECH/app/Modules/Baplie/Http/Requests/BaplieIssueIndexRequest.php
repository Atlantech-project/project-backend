<?php

namespace App\Modules\Baplie\Http\Requests;

use App\Modules\Baplie\Enums\BaplieParseIssueSeverity;
use App\Modules\Shared\Http\Pagination\PageRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query string of `GET /api/v1/baplie-files/{baplieFile}/issues` (P3-H4, P-31): page and the filter `severity`.
 */
class BaplieIssueIndexRequest extends FormRequest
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
            'severity' => ['sometimes', 'string', Rule::enum(BaplieParseIssueSeverity::class)],
        ];
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
