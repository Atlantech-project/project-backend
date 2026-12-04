<?php

namespace App\Modules\Berthing\Http\Requests;

/**
 * Body of return, reject and cancel (P3-G3): the `reason` is mandatory (FR-BR-05, FR-BR-08, FR-BR-09) and fits the
 * history note (VARCHAR 500).
 */
class ReasonedBerthingRequestDecisionRequest extends BerthingRequestDecisionRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            ...parent::rules(),
        ];
    }
}
