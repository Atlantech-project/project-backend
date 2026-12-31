<?php

namespace App\Modules\Execution\Http\Requests;

use App\Modules\Shared\Http\Pagination\PageRequest;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Query string of `GET /api/v1/sync/events` (CT-07 section 5): `from` included, `to` not, at most 31 days.
 */
class SyncEventsIndexRequest extends FormRequest
{
    private const int MAX_DAYS = 31;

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
            'from' => ['required', ...ZonedDateTime::rules()],
            'to' => ['required', ...ZonedDateTime::rules()],
            ...PageRequest::rules(),
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['from', 'to'])) {
                return;
            }

            if ($this->to()->lessThanOrEqualTo($this->from())) {
                $validator->errors()->add('to', __('errors.sync.period_order'));
            } elseif ($this->to()->greaterThan($this->from()->addDays(self::MAX_DAYS))) {
                $validator->errors()->add('to', __('errors.sync.period_length', ['days' => self::MAX_DAYS]));
            }
        }];
    }

    public function from(): CarbonImmutable
    {
        return ZonedDateTime::toUtc($this->string('from')->value());
    }

    public function to(): CarbonImmutable
    {
        return ZonedDateTime::toUtc($this->string('to')->value());
    }
}
