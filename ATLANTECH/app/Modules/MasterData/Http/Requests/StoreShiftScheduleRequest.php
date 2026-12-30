<?php

namespace App\Modules\MasterData\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Body of `POST /api/v1/pilot-schedules`, `POST /api/v1/tug-master-schedules` (P2-F3, Q7) and
 * `POST /api/v1/terminals/{terminal}/supervisor-schedules` (P5-M5): a batch of entries, all saved or none. The person must have
 * the profile of the endpoint (supervisors have none); the rules on dates, roles and shifts are in the service.
 */
class StoreShiftScheduleRequest extends FormRequest
{
    public const int MAX_ENTRIES = 100;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        [$table, $column] = match (true) {
            $this->routeIs('pilot-schedules.*') => ['pilot_profiles', 'user_id'],
            $this->routeIs('tug-master-schedules.*') => ['tug_master_profiles', 'user_id'],
            default => ['users', 'id'],
        };

        return [
            'entries' => ['required', 'array', 'min:1', 'max:'.self::MAX_ENTRIES],
            'entries.*' => ['required', 'array:user_id,shift_date,port_shift_id'],
            'entries.*.user_id' => ['required', 'integer', Rule::exists($table, $column)],
            'entries.*.shift_date' => ['required', 'date_format:Y-m-d'],
            'entries.*.port_shift_id' => ['required', 'integer', Rule::exists('port_shifts', 'id')],
        ];
    }
}
