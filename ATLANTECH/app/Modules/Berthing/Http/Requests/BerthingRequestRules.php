<?php

namespace App\Modules\Berthing\Http\Requests;

use App\Modules\Berthing\Enums\BerthingRequestCargoOperation;
use App\Modules\Berthing\Enums\BerthingRequestCargoQuantityUnit;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The per-call particulars and cargo lines of a berthing request (FR-BR-01). The rules repeat the CHECKs `chk_br_cb`,
 * `chk_br_tonnage`, `chk_br_departure_draft`, `chk_br_ports`, `chk_br_loading` and `chk_brc_quantity` and the column
 * sizes, so a bad value is a 422 and never a database error.
 */
final class BerthingRequestRules
{
    private const int MAX_INT = 2147483647;

    /**
     * Keeps the UTC value, and the same-call window around it, inside the years a DATETIME column holds.
     */
    private const string LATEST_ETA = '9000-01-01T00:00:00Z';

    /**
     * @return array<string, list<mixed>>
     */
    public static function perCall(): array
    {
        $draft = ['numeric', 'decimal:0,2', 'gt:0', 'max:999.99'];
        $unLocode = ['nullable', 'string', 'regex:/\A[A-Z]{2}[A-Z2-9]{3}\z/'];
        $tonnage = ['required', 'integer', 'min:1', 'max:'.self::MAX_INT];

        return [
            'carrier_voyage_number' => ['required', 'string', 'max:17'],
            'requested_eta' => ['required', ...ZonedDateTime::rules(), 'before:'.self::LATEST_ETA],
            'arrival_draft' => ['required', ...$draft],
            'departure_draft' => ['nullable', ...$draft],
            'previous_port' => $unLocode,
            'next_port' => $unLocode,
            'block_coefficient' => ['required', 'numeric', 'decimal:0,3', 'gt:0.3', 'lt:1'],
            'gross_tonnage' => $tonnage,
            'deadweight_tonnes' => $tonnage,
            'loading_container_count' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_INT],
        ];
    }

    /**
     * The carrier voyage number is kept upper-case (DEC-64 Q3) so the BAPLIE match and the per-vessel rule compare like
     * with like. Leading and trailing spaces are already removed by the `TrimStrings` middleware.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normaliseVoyage(array $input): array
    {
        if (isset($input['carrier_voyage_number']) && is_string($input['carrier_voyage_number'])) {
            return ['carrier_voyage_number' => strtoupper($input['carrier_voyage_number'])];
        }

        return [];
    }

    /**
     * The primary key of `berthing_request_cargos` is the request, the cargo type and the operation.
     */
    public static function checkCargoLinesAreDistinct(Validator $validator, mixed $cargo): void
    {
        if ($validator->errors()->has('cargo') || $validator->errors()->has('cargo.*')) {
            return;
        }

        $seen = [];

        foreach ($cargo ?? [] as $index => $line) {
            $key = (int) $line['cargo_type_id'].'|'.$line['operation'];

            if (isset($seen[$key])) {
                $validator->errors()->add("cargo.{$index}.cargo_type_id", 'errors.berthing_requests.cargo_line_duplicate');
            }

            $seen[$key] = true;
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function cargo(): array
    {
        return [
            'cargo' => ['sometimes', 'nullable', 'array', 'list'],
            'cargo.*' => ['array'],
            'cargo.*.cargo_type_id' => ['required', 'integer'],
            'cargo.*.operation' => ['required', Rule::enum(BerthingRequestCargoOperation::class)],
            'cargo.*.quantity' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
            'cargo.*.quantity_unit' => ['required', Rule::enum(BerthingRequestCargoQuantityUnit::class)],
        ];
    }
}
