<?php

namespace App\Modules\Recommendation\Http\Requests;

use App\Modules\Shared\Support\VersionToken;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of an entry window decision that needs a reason (P4-J4): reject all windows (FR-EW-12) and reopen (FR-EW-14).
 * The reason fits `entry_window_proposals.rejection_reason` and the history note (VARCHAR 500).
 */
class ReasonedEntryWindowDecisionRequest extends FormRequest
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
            'reason' => ['required', 'string', 'max:500'],
            'version' => VersionToken::rules(),
        ];
    }
}
