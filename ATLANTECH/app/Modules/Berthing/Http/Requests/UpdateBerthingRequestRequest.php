<?php

namespace App\Modules\Berthing\Http\Requests;

use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\ExternalSystem;
use App\Modules\MasterData\Services\PortSettingBerthingRules;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use App\Modules\Shared\Support\VersionToken;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Body of `PUT /api/v1/berthing-requests/{berthingRequest}` (P3-G3, FR-BR-05): every field optional (a field that is not
 * sent keeps its value), with the request's `version`; a sent `cargo` replaces the list. The vessel is not changed
 * (lead, 2026-12-04): a wrong vessel is cancelled and created again. Rules that need the vessel or the terminal are
 * checked by `BerthingRequestService` inside its transaction.
 */
class UpdateBerthingRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(BerthingRequestRules::normaliseVoyage($this->all()));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('berthingRequest');
        $egmswId = ExternalSystem::query()->where('code', 'EGMSW')->value('id');

        return [
            'requested_terminal_id' => ['sometimes', 'required', 'integer', 'exists:terminals,id'],
            ...array_map(fn (array $rules): array => ['sometimes', ...$rules], BerthingRequestRules::perCall()),
            'egmsw_trip_number' => [
                'sometimes', 'nullable', 'string', 'max:100',
                Rule::unique('berthing_requests', 'external_reference')->where('external_system_id', $egmswId)
                    ->ignore($current instanceof BerthingRequest ? $current->id : null),
            ],
            ...BerthingRequestRules::cargo(),
            'vessel' => ['prohibited'],
            'vessel_id' => ['prohibited'],
            'status' => ['prohibited'],
            'source' => ['prohibited'],
            'submitted_by' => ['prohibited'],
            'version' => VersionToken::rules(),
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(PortSettingBerthingRules $settings): array
    {
        return [
            fn (Validator $validator) => $this->checkChangedEta($validator, $settings),
            fn (Validator $validator) => BerthingRequestRules::checkCargoLinesAreDistinct($validator, $this->input('cargo')),
        ];
    }

    /**
     * The past-tolerance rule applies to a new arrival time only: an unchanged one may be older by now.
     */
    private function checkChangedEta(Validator $validator, PortSettingBerthingRules $settings): void
    {
        $current = $this->route('berthingRequest');

        if (! $this->has('requested_eta') || $validator->errors()->has('requested_eta') || ! $current instanceof BerthingRequest) {
            return;
        }

        $eta = ZonedDateTime::toUtc($this->string('requested_eta')->value())->startOfSecond();

        if (! $eta->equalTo($current->requested_eta) && $eta->lt(now()->subHours($settings->etaPastToleranceHours()))) {
            $validator->errors()->add('requested_eta', 'errors.berthing_requests.eta_too_old');
        }
    }
}
