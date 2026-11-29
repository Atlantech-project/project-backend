<?php

namespace App\Modules\Berthing\Http\Requests;

use App\Modules\MasterData\Models\ExternalSystem;
use App\Modules\MasterData\Services\PortSettingBerthingRules;
use App\Modules\MasterData\Support\ImoNumber;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Body of `POST /api/v1/berthing-requests` (P3-G1, FR-BR-01 to FR-BR-03). The `vessel` block is required even for a known
 * IMO, whose stored particulars are then used and the sent ones ignored (Q2). The rules here need only the body (and the
 * uniqueness of the trip number); the ones that depend on the vessel or the terminal actually used are checked by
 * `BerthingRequestService` inside its transaction.
 */
class StoreBerthingRequestRequest extends FormRequest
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
        $egmswId = ExternalSystem::query()->where('code', 'EGMSW')->value('id');

        return [
            'vessel' => ['required', 'array'],
            'vessel.imo_number' => ['required', 'string'],
            'vessel.name' => ['required', 'string', 'max:120'],
            'vessel.vessel_type_id' => ['required', 'integer', 'exists:vessel_types,id'],
            'vessel.loa' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999.99'],
            'vessel.beam' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999.99', 'lt:vessel.loa'],
            'vessel.max_draft' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999.99'],
            'vessel.net_tonnage' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'vessel.moulded_depth' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:999.99'],
            'vessel.call_sign' => ['nullable', 'string', 'max:10'],
            'vessel.flag_state' => ['nullable', 'string', 'regex:/\A[A-Z]{2}\z/'],
            'requested_terminal_id' => ['required', 'integer', 'exists:terminals,id'],
            ...BerthingRequestRules::perCall(),
            'egmsw_trip_number' => [
                'nullable', 'string', 'max:100',
                Rule::unique('berthing_requests', 'external_reference')->where('external_system_id', $egmswId),
            ],
            ...BerthingRequestRules::cargo(),
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(PortSettingBerthingRules $settings): array
    {
        return [
            $this->checkImoNumber(...),
            fn (Validator $validator) => $this->checkRequestedEta($validator, $settings),
            $this->checkCargoLinesAreDistinct(...),
        ];
    }

    private function checkImoNumber(Validator $validator): void
    {
        if ($validator->errors()->has('vessel.imo_number')) {
            return;
        }

        if (! ImoNumber::isValid($this->string('vessel.imo_number')->value())) {
            $validator->errors()->add('vessel.imo_number', 'errors.vessels.imo_check_digit');
        }
    }

    private function checkRequestedEta(Validator $validator, PortSettingBerthingRules $settings): void
    {
        if ($validator->errors()->has('requested_eta')) {
            return;
        }

        $oldestAllowed = now()->subHours($settings->etaPastToleranceHours());

        if (ZonedDateTime::toUtc($this->string('requested_eta')->value())->lt($oldestAllowed)) {
            $validator->errors()->add('requested_eta', 'errors.berthing_requests.eta_too_old');
        }
    }

    /**
     * The primary key of `berthing_request_cargos` is the request, the cargo type and the operation.
     */
    private function checkCargoLinesAreDistinct(Validator $validator): void
    {
        if ($validator->errors()->has('cargo') || $validator->errors()->has('cargo.*')) {
            return;
        }

        $seen = [];

        foreach ($this->input('cargo') ?? [] as $index => $line) {
            $key = (int) $line['cargo_type_id'].'|'.$line['operation'];

            if (isset($seen[$key])) {
                $validator->errors()->add("cargo.{$index}.cargo_type_id", 'errors.berthing_requests.cargo_line_duplicate');
            }

            $seen[$key] = true;
        }
    }
}
