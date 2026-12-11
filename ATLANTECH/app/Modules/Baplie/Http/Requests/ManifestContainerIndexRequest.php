<?php

namespace App\Modules\Baplie\Http\Requests;

use App\Modules\Shared\Http\Pagination\PageRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query string of `GET /api/v1/berthing-requests/{berthingRequest}/containers` (P3-H4, P-33): page, `full_empty`
 * (`MISSING` = a line that is incomplete: no full/empty or no port of discharge, CT-12) and `q`, a container number prefix.
 */
class ManifestContainerIndexRequest extends FormRequest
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
            'full_empty' => ['sometimes', 'string', Rule::in(['FULL', 'EMPTY', 'MISSING'])],
            'q' => ['sometimes', 'string', 'min:1', 'max:11'],
        ];
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
