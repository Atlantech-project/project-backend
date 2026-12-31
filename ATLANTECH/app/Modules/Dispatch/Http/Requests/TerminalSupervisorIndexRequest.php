<?php

namespace App\Modules\Dispatch\Http\Requests;

use App\Modules\Shared\Http\Pagination\PageRequest;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Query of `GET /api/v1/terminals/{terminal}/supervisors` (P5-M4).
 */
class TerminalSupervisorIndexRequest extends FormRequest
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
            'at' => ['sometimes', ...ZonedDateTime::rules()],
        ];
    }

    public function at(): CarbonImmutable
    {
        return $this->has('at') ? ZonedDateTime::toUtc($this->validated('at')) : CarbonImmutable::now();
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
