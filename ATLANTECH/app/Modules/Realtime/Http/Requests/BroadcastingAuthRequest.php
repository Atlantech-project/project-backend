<?php

namespace App\Modules\Realtime\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of `POST /api/v1/broadcasting/auth` (CT-06 §1), in the Pusher field names, as a form or JSON.
 */
class BroadcastingAuthRequest extends FormRequest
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
            // Two numbers that Reverb gives the connection, for example "1234.5678". The Pusher library throws on anything else.
            'socket_id' => ['required', 'string', 'max:50', 'regex:/\A\d+\.\d+\z/'],
            'channel_name' => ['required', 'string', 'max:164'],
        ];
    }
}
