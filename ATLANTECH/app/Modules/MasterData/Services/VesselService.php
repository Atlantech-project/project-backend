<?php

namespace App\Modules\MasterData\Services;

use App\Modules\MasterData\Models\Vessel;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Editing a vessel's particulars (P3-H7, FR-BQ-13, sequence 2.8). `call_sign` is required and may be corrected; only the
 * Backend writes it (DEC-64). `flag_state` is also filled by the BAPLIE worker, so the Backend writes it only while it is
 * empty (CT-15, P1-B5).
 */
class VesselService
{
    private const array ATTRIBUTES = ['name', 'vessel_type_id', 'loa', 'beam', 'max_draft', 'net_tonnage', 'moulded_depth', 'call_sign'];

    private const array FILLED_ONCE = ['flag_state'];

    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  array<string, mixed>  $data  Validated particulars; only the keys sent.
     *
     * @throws ValidationException 422 for a second value of `flag_state`, or a beam not below the length.
     */
    public function update(Vessel $vessel, array $data, string $version, int $actorId): Vessel
    {
        return $this->audit->transaction(function () use ($vessel, $data, $version, $actorId): Vessel {
            $locked = VersionToken::lockAndAssert($vessel, $version);

            $this->fillOnce($locked, Arr::only($data, self::FILLED_ONCE));
            $locked->fill(Arr::only($data, self::ATTRIBUTES));
            $this->assertBeamBelowLength($locked);

            $locked->save();
            $this->audit->recordUpdated($locked, $actorId);

            return $locked;
        });
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function fillOnce(Vessel $vessel, array $values): void
    {
        foreach ($values as $column => $value) {
            $stored = $vessel->getAttribute($column);

            if ($stored === $value) {
                continue;
            }

            if ($stored !== null) {
                throw ValidationException::withMessages([$column => 'errors.vessels.already_set']);
            }

            $vessel->forceFill([$column => $value]);
        }
    }

    private function assertBeamBelowLength(Vessel $vessel): void
    {
        if ((float) $vessel->beam >= (float) $vessel->loa) {
            throw ValidationException::withMessages(['beam' => 'errors.vessels.beam_not_below_loa']);
        }
    }
}
