<?php

namespace App\Modules\Berthing\Http\Requests;

use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Shared\Http\Pagination\PageRequest;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query string of `GET /api/v1/berthing-requests` (P3-G4, P-34): page, `status`, `terminal_id` (scope checked by
 * `TerminalScope::authorize`), `vessel_id`, the text search `q` (IMO number or vessel name) and the arrival window
 * `eta_from` / `eta_to` (both included, with `Z` or an offset).
 */
class BerthingRequestIndexRequest extends FormRequest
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
            'status' => ['sometimes', 'string', Rule::enum(BerthingRequestStatus::class)],
            'terminal_id' => ['sometimes', 'integer', 'min:1'],
            'vessel_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'string', 'min:1', 'max:120'],
            'carrier_voyage_number' => ['sometimes', 'string', 'min:1', 'max:17'],
            'eta_from' => ['sometimes', ...ZonedDateTime::rules()],
            'eta_to' => ['sometimes', ...ZonedDateTime::rules(), ...($this->has('eta_from') ? ['after_or_equal:eta_from'] : [])],
        ];
    }

    public function page(): PageRequest
    {
        return new PageRequest((int) $this->query('page', 1), (int) $this->query('per_page', PageRequest::DEFAULT_PER_PAGE));
    }
}
