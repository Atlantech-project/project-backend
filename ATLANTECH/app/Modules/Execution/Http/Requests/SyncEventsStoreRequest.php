<?php

namespace App\Modules\Execution\Http\Requests;

use App\Modules\Shared\Support\IdempotencyStore;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of `POST /api/v1/sync/events`. Only what refuses the whole request (CT-07 section 3); each event is checked
 * on its own.
 */
class SyncEventsStoreRequest extends FormRequest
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
            'events' => ['present', 'array', 'list', 'max:100'],
            'events.*.client_event_id' => IdempotencyStore::keyRules(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(): array
    {
        return array_values($this->input('events', []));
    }
}
