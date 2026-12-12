<?php

namespace App\Modules\MasterData\Http\Requests;

use App\Modules\Shared\Http\Pagination\PageRequest;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Query string of `GET /api/v1/vessels` (BE-LK1): page, `imo_number` (exact, the P-35 look-up) and the text search `q`
 * (start of the IMO number, or part of the name or call sign).
 */
class VesselIndexRequest extends FormRequest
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
            'imo_number' => ['sometimes', 'string', 'regex:/\A[0-9]{7}\z/'],
            'q' => ['sometimes', 'string', 'min:1', 'max:100'],
        ];
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
