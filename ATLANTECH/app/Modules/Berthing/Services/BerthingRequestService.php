<?php

namespace App\Modules\Berthing\Services;

use App\Modules\Access\Models\User;
use App\Modules\Berthing\Enums\BerthingRequestSource;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Enums\DataSource;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestCargo;
use App\Modules\MasterData\Models\ExternalSystem;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\TerminalCargoType;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Services\PortSettingBerthingRules;
use App\Modules\MasterData\Services\VesselRegistry;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Http\Validation\ZonedDateTime;
use App\Modules\Shared\Support\VersionToken;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Creating (P3-G1, FR-BR-01 to FR-BR-04) and editing (P3-G3, FR-BR-05) a berthing request. On creation the vessel (when
 * new), the request, its cargo lines, its first history row and the audit rows are stored in one transaction, or none of
 * them. The status is never changed here.
 */
class BerthingRequestService
{
    /**
     * A request in one of these statuses does not block a new one (Q9a). `PLAN_CANCELLED` is here because a call that does
     * not continue stays in it for good (SM-4).
     */
    private const array NON_BLOCKING_STATUSES = [
        BerthingRequestStatus::Completed,
        BerthingRequestStatus::Rejected,
        BerthingRequestStatus::Cancelled,
        BerthingRequestStatus::PlanCancelled,
    ];

    private const array PER_CALL_ATTRIBUTES = [
        'requested_terminal_id', 'arrival_draft', 'departure_draft', 'previous_port', 'next_port', 'block_coefficient',
        'gross_tonnage', 'deadweight_tonnes', 'loading_container_count', 'carrier_voyage_number',
    ];

    private const array CARGO_ATTRIBUTES = ['cargo_type_id', 'operation', 'quantity', 'quantity_unit'];

    private const string CONTAINER_VESSEL_TYPE = 'CONTAINER';

    private const array EDITABLE_STATUSES = [BerthingRequestStatus::Submitted, BerthingRequestStatus::NeedsRevision];

    public function __construct(
        private readonly AuditService $audit,
        private readonly VesselRegistry $vessels,
        private readonly BerthingRequestTransitions $transitions,
        private readonly PortSettingBerthingRules $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $data  The validated body of `StoreBerthingRequestRequest`.
     * @param  string  $route  Method and path of the request, for the audit row of a refusal.
     *
     * @throws ValidationException 422 for a rule that depends on the vessel or the terminal.
     * @throws ApiProblemException 409 CONFLICT when the vessel already has an open request for this call or with this
     *                             carrier voyage number (DEC-64).
     */
    public function create(array $data, User $actor, string $route): BerthingRequest
    {
        $eta = ZonedDateTime::toUtc($data['requested_eta'])->startOfSecond();
        $cargo = $data['cargo'] ?? [];
        // Read once, before the transaction, so the check and the refusal message use the same number.
        $windowHours = $this->settings->sameCallWindowHours();

        $vesselId = null;

        $outcome = $this->vessels->transactionWithVessel($data['vessel'], $actor->id, function (Vessel $vessel) use ($data, $actor, $eta, $cargo, $windowHours, &$vesselId): BerthingRequest|string {
            $vesselId = $vessel->id;
            $this->assertFitsVesselAndTerminal($data, $cargo, $vessel);

            if ($this->hasOpenRequestForSameCall($vessel->id, $eta, $windowHours)) {
                return 'vessel_has_open_request';
            }

            if ($this->hasOpenRequestWithVoyage($vessel->id, $data['carrier_voyage_number'])) {
                return 'voyage_taken';
            }

            return $this->store($data, $cargo, $eta, $vessel, $actor);
        });

        if (is_string($outcome)) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, $outcome, $actor->id, $actor->username, 'vessels', $vesselId);

            throw new ApiProblemException(ErrorCode::Conflict, __('errors.berthing_requests.'.$outcome, ['hours' => $windowHours]));
        }

        return $outcome;
    }

    /**
     * Edit a request that has not been approved yet. The vessel stays; the creation rules apply to the result, and the
     * same-call rule again when the arrival time changes. A sent `cargo` replaces the list. Nothing changed: nothing
     * written.
     *
     * @param  array<string, mixed>  $data  The validated fields of `UpdateBerthingRequestRequest`, without `version`.
     *
     * @throws ValidationException 422 for a rule that depends on the vessel or the terminal.
     * @throws ApiProblemException 409 VERSION_CONFLICT, or CONFLICT after approval, for another open request
     *                             or for an open request with the same carrier voyage number (DEC-64).
     */
    public function update(BerthingRequest $request, array $data, string $version, User $actor, string $route): BerthingRequest
    {
        $windowHours = $this->settings->sameCallWindowHours();

        $outcome = $this->audit->transaction(function () use ($request, $data, $version, $actor, $windowHours): BerthingRequest|string {
            // The vessel first, as on creation: writes for one vessel wait for each other.
            $vessel = Vessel::query()->lockForUpdate()->findOrFail($request->vessel_id);
            $locked = VersionToken::lockAndAssert($request, $version);

            if (! in_array($locked->status, self::EDITABLE_STATUSES, true)) {
                return 'not_editable';
            }

            $oldCargo = $this->cargoOf($locked);
            $newCargo = array_key_exists('cargo', $data) ? $this->normaliseCargo($data['cargo'] ?? []) : $oldCargo;

            $locked->fill(Arr::only($data, self::PER_CALL_ATTRIBUTES));

            if (isset($data['requested_eta'])) {
                $locked->requested_eta = ZonedDateTime::toUtc($data['requested_eta'])->startOfSecond();
            }

            if (array_key_exists('egmsw_trip_number', $data)) {
                $locked->external_reference = $data['egmsw_trip_number'];
                $locked->external_system_id = $this->externalSystemFor($data['egmsw_trip_number']);
            }

            // A sent list is checked in the order it was sent, so an error names the right line.
            $this->assertFitsVesselAndTerminal(
                $locked->only(['requested_terminal_id', 'arrival_draft', 'loading_container_count']),
                array_values($data['cargo'] ?? $newCargo),
                $vessel,
            );

            if ($locked->isDirty('requested_eta') && $this->hasOpenRequestForSameCall($vessel->id, $locked->requested_eta->toImmutable(), $windowHours, $locked->id)) {
                return 'vessel_has_open_request';
            }

            if ($locked->isDirty('carrier_voyage_number') && $this->hasOpenRequestWithVoyage($vessel->id, $locked->carrier_voyage_number, $locked->id)) {
                return 'voyage_taken';
            }

            $cargoChanged = $oldCargo !== $newCargo;
            // The lines reference (request, terminal): they are removed before the terminal changes and written again.
            $rewriteCargo = $cargoChanged || $locked->isDirty('requested_terminal_id');

            if ($rewriteCargo) {
                BerthingRequestCargo::query()->where('berthing_request_id', $locked->id)->delete();
            }

            try {
                $locked->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['egmsw_trip_number' => 'errors.berthing_requests.trip_number_taken']);
            }

            $this->audit->recordUpdated($locked, $actor->id);

            if ($rewriteCargo) {
                foreach ($newCargo as $line) {
                    $locked->berthingRequestCargos()->create([...$line, 'terminal_id' => $locked->requested_terminal_id]);
                }
            }

            if ($cargoChanged) {
                if (! $locked->wasChanged()) {
                    $locked->touch();
                }

                $this->audit->record(AuditLogAction::Update, $locked->getTable(), $locked->id, $actor->id, ['cargo' => $oldCargo], ['cargo' => $newCargo]);
            }

            return $locked->refresh();
        });

        if (is_string($outcome)) {
            $this->audit->rejectedAttempt($route, ErrorCode::Conflict, $outcome, $actor->id, $actor->username, $request->getTable(), $request->id);

            throw new ApiProblemException(ErrorCode::Conflict, __('errors.berthing_requests.'.$outcome, ['hours' => $windowHours]));
        }

        return $outcome;
    }

    /**
     * @return list<array{cargo_type_id: int, operation: string, quantity: float, quantity_unit: string}>
     */
    private function cargoOf(BerthingRequest $request): array
    {
        return $this->normaliseCargo(BerthingRequestCargo::query()->where('berthing_request_id', $request->id)->get()
            ->map(fn (BerthingRequestCargo $line): array => $line->attributesToArray())
            ->all());
    }

    /**
     * Comparable and writable cargo lines, in one order.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array{cargo_type_id: int, operation: string, quantity: float, quantity_unit: string}>
     */
    private function normaliseCargo(array $lines): array
    {
        $normalised = array_map(fn (array $line): array => [
            'cargo_type_id' => (int) $line['cargo_type_id'],
            'operation' => (string) $line['operation'],
            'quantity' => (float) $line['quantity'],
            'quantity_unit' => (string) $line['quantity_unit'],
        ], array_values($lines));

        usort($normalised, fn (array $a, array $b): int => [$a['cargo_type_id'], $a['operation']] <=> [$b['cargo_type_id'], $b['operation']]);

        return $normalised;
    }

    /**
     * @throws ApiProblemException 503 when a trip number is sent and the `EGMSW` reference row is not seeded.
     */
    private function externalSystemFor(?string $tripNumber): ?int
    {
        if ($tripNumber === null) {
            return null;
        }

        return ExternalSystem::query()->where('code', 'EGMSW')->value('id')
            ?? throw new ApiProblemException(ErrorCode::ServiceUnavailable);
    }

    /**
     * The rules that need the vessel actually used (the stored one for a known IMO, Q2) and the target terminal. All
     * failures are reported together; throwing inside the transaction also removes a vessel just created.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $cargo
     *
     * @throws ValidationException
     */
    private function assertFitsVesselAndTerminal(array $data, array $cargo, Vessel $vessel): void
    {
        $errors = [];

        // A shared lock: the terminal cannot be deactivated before this request is stored (P2-F2 Q8).
        $terminal = Terminal::query()->sharedLock()->findOrFail($data['requested_terminal_id']);

        if (! $terminal->is_active) {
            $errors['requested_terminal_id'] = 'errors.berthing_requests.terminal_inactive';
        }

        if ((float) $data['arrival_draft'] > (float) $vessel->max_draft) {
            $errors['arrival_draft'] = 'errors.berthing_requests.arrival_draft_exceeds_max';
        }

        if ($vessel->vesselType->code !== self::CONTAINER_VESSEL_TYPE) {
            if ($cargo === []) {
                $errors['cargo'] = 'errors.berthing_requests.cargo_required';
            }

            if (isset($data['loading_container_count'])) {
                $errors['loading_container_count'] = 'errors.berthing_requests.loading_count_not_container';
            }
        }

        $handled = TerminalCargoType::query()->where('terminal_id', $terminal->id)->pluck('cargo_type_id')->map(intval(...))->all();

        foreach ($cargo as $index => $line) {
            if (! in_array((int) $line['cargo_type_id'], $handled, true)) {
                $errors["cargo.{$index}.cargo_type_id"] = 'errors.berthing_requests.cargo_type_not_handled';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * On any terminal: a vessel cannot make two calls at the same time. Two arrivals at most `$windowHours` apart are one
     * call (Q9a, `berthing_same_call_window_hours`).
     */
    private function hasOpenRequestForSameCall(int $vesselId, CarbonImmutable $eta, int $windowHours, ?int $exceptId = null): bool
    {
        return BerthingRequest::query()
            ->where('vessel_id', $vesselId)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->whereNotIn('status', self::NON_BLOCKING_STATUSES)
            ->whereBetween('requested_eta', [$eta->subHours($windowHours), $eta->addHours($windowHours)])
            ->exists();
    }

    /**
     * The BAPLIE match keys a call on the vessel and the carrier voyage number (DEC-64), so two open requests of one
     * vessel cannot share a voyage number. A closed request frees it. Checked under the vessel lock.
     */
    private function hasOpenRequestWithVoyage(int $vesselId, string $voyageNumber, ?int $exceptId = null): bool
    {
        return BerthingRequest::query()
            ->where('vessel_id', $vesselId)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->whereNotIn('status', self::NON_BLOCKING_STATUSES)
            ->where('carrier_voyage_number', $voyageNumber)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $cargo
     */
    private function store(array $data, array $cargo, CarbonImmutable $eta, Vessel $vessel, User $actor): BerthingRequest
    {
        $berthingRequest = $this->insertRequest($data, $eta, $vessel, $actor);

        foreach ($cargo as $line) {
            $berthingRequest->berthingRequestCargos()->create([
                ...Arr::only($line, self::CARGO_ATTRIBUTES),
                'terminal_id' => $berthingRequest->requested_terminal_id,
            ]);
        }

        $this->transitions->recordCreation($berthingRequest, $actor);

        $berthingRequest->refresh()->load(['vessel', 'berthingRequestCargos']);

        $this->audit->record(AuditLogAction::Create, $berthingRequest->getTable(), $berthingRequest->id, $actor->id, null, [
            ...$berthingRequest->attributesToArray(),
            'cargo' => $berthingRequest->berthingRequestCargos
                ->map(fn (BerthingRequestCargo $line): array => Arr::only($line->attributesToArray(), self::CARGO_ATTRIBUTES))
                ->all(),
        ]);

        return $berthingRequest;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException 422 when the trip number was taken after validation.
     * @throws ApiProblemException 503 when a trip number is sent and the `EGMSW` reference row is not seeded.
     */
    private function insertRequest(array $data, CarbonImmutable $eta, Vessel $vessel, User $actor): BerthingRequest
    {
        $tripNumber = $data['egmsw_trip_number'] ?? null;
        $externalSystemId = $tripNumber === null ? null : ExternalSystem::query()->where('code', 'EGMSW')->value('id');

        if ($tripNumber !== null && $externalSystemId === null) {
            throw new ApiProblemException(ErrorCode::ServiceUnavailable);
        }

        try {
            $berthingRequest = new BerthingRequest([
                ...Arr::only($data, self::PER_CALL_ATTRIBUTES),
                'vessel_id' => $vessel->id,
                'source' => BerthingRequestSource::Manual,
                'submitted_by' => $actor->id,
                'external_system_id' => $externalSystemId,
                'external_reference' => $tripNumber,
                'requested_eta' => $eta,
                'draft_source' => DataSource::Manual,
                'eta_source' => DataSource::Manual,
                'ports_source' => DataSource::Manual,
            ]);
            // Not fillable: only the first status is set here, on the insert (P3-G2 Q2).
            $berthingRequest->forceFill(['status' => BerthingRequestStatus::Submitted])->save();

            return $berthingRequest;
        } catch (UniqueConstraintViolationException) {
            // The only unique key a new request can break is `uq_br_external_ref`.
            throw ValidationException::withMessages(['egmsw_trip_number' => 'errors.berthing_requests.trip_number_taken']);
        }
    }
}
