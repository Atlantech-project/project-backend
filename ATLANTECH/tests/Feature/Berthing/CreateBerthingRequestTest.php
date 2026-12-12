<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\Berthing\Models\BerthingRequestCargo;
use App\Modules\Berthing\Models\BerthingRequestStatusHistory;
use App\Modules\Berthing\Services\BerthingRequestService;
use App\Modules\Berthing\Services\BerthingRequestTransitions;
use App\Modules\MasterData\Models\CargoType;
use App\Modules\MasterData\Models\ExternalSystem;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\TerminalCargoType;
use App\Modules\MasterData\Models\Vessel;
use App\Modules\MasterData\Models\VesselType;
use App\Modules\MasterData\Services\PortSettingBerthingRules;
use App\Modules\MasterData\Services\VesselRegistry;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use Database\Seeders\PortSettingsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

/*
 * P3-G1 `POST /berthing-requests` (FR-BR-01 to FR-BR-04): the vessel found or created by IMO, the per-call particulars and
 * cargo lines, one transaction, the 422 rules and the 409 for a second open request of the same call. Rolled back after
 * each test.
 */

const NEW_IMO = '9074729';
const NOW = '2026-12-01T08:00:00Z';

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->travelTo(NOW);
    $this->seed(PortSettingsSeeder::class);

    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->egmsw = ExternalSystem::factory()->create(['code' => 'EGMSW']);
    $this->containerType = VesselType::factory()->create(['code' => 'CONTAINER']);
    $this->bulkType = VesselType::factory()->create(['code' => 'BULK_CARRIER']);
    $this->terminal = Terminal::factory()->create(['is_active' => true]);
    $this->grain = CargoType::factory()->create();
    TerminalCargoType::factory()->create(['terminal_id' => $this->terminal->id, 'cargo_type_id' => $this->grain->id]);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * A complete body for a new container vessel; `$overrides` use dot paths. Each body has its own carrier voyage number,
 * so two bodies are two calls unless a test sends the same number (DEC-64).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function requestBody(array $overrides = []): array
{
    static $voyage = 0;

    $body = [
        'vessel' => [
            'imo_number' => NEW_IMO,
            'name' => 'Nile Trader',
            'vessel_type_id' => test()->containerType->id,
            'loa' => 294.10,
            'beam' => 32.20,
            'max_draft' => 13.50,
            'call_sign' => 'SUNT',
        ],
        'requested_terminal_id' => test()->terminal->id,
        'carrier_voyage_number' => sprintf('%03dE', ++$voyage),
        'requested_eta' => '2026-12-05T06:00:00+02:00',
        'arrival_draft' => 12.40,
        'block_coefficient' => 0.680,
        'gross_tonnage' => 54000,
        'deadweight_tonnes' => 68000,
    ];

    foreach ($overrides as $path => $value) {
        data_set($body, $path, $value);
    }

    return $body;
}

/**
 * @return array<string, mixed>
 */
function grainLine(string $operation = 'DISCHARGE', ?int $cargoTypeId = null): array
{
    return ['cargo_type_id' => $cargoTypeId ?? test()->grain->id, 'operation' => $operation, 'quantity' => 12000.5, 'quantity_unit' => 'TONNES'];
}

/**
 * @param  array<string, mixed>  $body
 */
function createRequest(array $body): TestResponse
{
    return test()->actingAs(test()->staff, 'web')->postJson('/api/v1/berthing-requests', $body);
}

/**
 * @return array<string, int>
 */
function storedRows(): array
{
    return [
        'vessels' => Vessel::query()->count(),
        'requests' => BerthingRequest::query()->count(),
        'cargo' => BerthingRequestCargo::query()->count(),
        'history' => BerthingRequestStatusHistory::query()->count(),
        'audit' => AuditLog::query()->count(),
    ];
}

it('creates the vessel, the request, its cargo and its first history row, and audits the two creates', function () {
    $response = createRequest(requestBody([
        'vessel.call_sign' => 'SUAB',
        'vessel.flag_state' => 'EG',
        'cargo' => [grainLine(), grainLine('LOAD')],
        'loading_container_count' => 800,
    ]))
        ->assertCreated()
        ->assertJsonPath('status', 'SUBMITTED')
        ->assertJsonPath('source', 'MANUAL')
        ->assertJsonPath('submitted_by', $this->staff->id)
        ->assertJsonPath('requested_eta', '2026-12-05T04:00:00.000000Z')
        ->assertJsonPath('loading_container_count', 800)
        ->assertJsonPath('egmsw_trip_number', null)
        ->assertJsonPath('vessel.imo_number', NEW_IMO)
        ->assertJsonPath('vessel.call_sign', 'SUAB')
        ->assertJsonCount(2, 'cargo');

    $request = BerthingRequest::query()->findOrFail($response->json('id'));
    $history = BerthingRequestStatusHistory::query()->sole();
    $audits = AuditLog::query()->where('action', AuditLogAction::Create)->orderBy('id')->get();

    expect($request->vessel->flag_state)->toBe('EG')
        ->and($response->json('version'))->toBeString()->not->toBeEmpty()
        ->and($history->berthing_request_id)->toBe($request->id)
        ->and($history->from_status)->toBeNull()
        ->and($history->to_status)->toBe(BerthingRequestStatus::Submitted)
        ->and($history->changed_by)->toBe($this->staff->id)
        ->and($audits->pluck('entity_type')->all())->toBe(['vessels', 'berthing_requests'])
        ->and($audits->last()->after_state['cargo'])->toHaveCount(2)
        ->and($audits->last()->actor_id)->toBe($this->staff->id);
});

it('uses a stored vessel unchanged and ignores the particulars sent for it', function () {
    $vessel = Vessel::factory()->create(['imo_number' => NEW_IMO, 'name' => 'Stored Name', 'vessel_type_id' => $this->containerType->id, 'max_draft' => 14.00]);
    $before = $vessel->refresh()->getRawOriginal();

    createRequest(requestBody(['vessel.name' => 'Typed Name', 'vessel.vessel_type_id' => $this->bulkType->id, 'vessel.max_draft' => 12.00, 'arrival_draft' => 13.90]))
        ->assertCreated()
        ->assertJsonPath('vessel.id', $vessel->id)
        ->assertJsonPath('vessel.name', 'Stored Name')
        ->assertJsonPath('vessel.max_draft', 14);

    expect($vessel->refresh()->getRawOriginal())->toBe($before)
        ->and(AuditLog::query()->where('entity_type', 'vessels')->exists())->toBeFalse();
});

it('refuses invalid input with 422 on the field and stores nothing', function (array $overrides, string $field, ?string $key = null) {
    $before = storedRows();

    $response = createRequest(requestBody($overrides))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['errors' => [$field]]);

    if ($key !== null) {
        expect($response->json('errors')[$field])->toBe([$key]);
    }

    expect(storedRows())->toBe($before);
})->with([
    'wrong IMO check digit' => [['vessel.imo_number' => '9074728'], 'vessel.imo_number', 'errors.vessels.imo_check_digit'],
    'IMO prefix' => [['vessel.imo_number' => 'IMO 9074729'], 'vessel.imo_number', 'errors.vessels.imo_check_digit'],
    'no vessel type' => [['vessel.vessel_type_id' => null], 'vessel.vessel_type_id'],
    'beam not below LOA' => [['vessel.beam' => 294.10], 'vessel.beam'],
    'lower-case flag' => [['vessel.flag_state' => 'eg'], 'vessel.flag_state'],
    'unknown terminal' => [['requested_terminal_id' => 999999], 'requested_terminal_id'],
    'naive ETA' => [['requested_eta' => '2026-12-05T06:00:00'], 'requested_eta'],
    'block coefficient 0.3' => [['block_coefficient' => 0.3], 'block_coefficient'],
    'block coefficient 1.0' => [['block_coefficient' => 1.0], 'block_coefficient'],
    'zero gross tonnage' => [['gross_tonnage' => 0], 'gross_tonnage'],
    'no deadweight' => [['deadweight_tonnes' => null], 'deadweight_tonnes'],
    'zero departure draft' => [['departure_draft' => 0], 'departure_draft'],
    'bad previous port' => [['previous_port' => 'eg001'], 'previous_port'],
    'bad next port' => [['next_port' => 'EGDA'], 'next_port'],
    'negative container count' => [['loading_container_count' => -1], 'loading_container_count'],
    'zero quantity' => [['cargo' => [['cargo_type_id' => 1, 'operation' => 'LOAD', 'quantity' => 0, 'quantity_unit' => 'TONNES']]], 'cargo.0.quantity'],
    'unknown operation' => [['cargo' => [['cargo_type_id' => 1, 'operation' => 'MOVE', 'quantity' => 1, 'quantity_unit' => 'TONNES']]], 'cargo.0.operation'],
    'arrival deeper than the new vessel' => [['arrival_draft' => 13.51], 'arrival_draft', 'errors.berthing_requests.arrival_draft_exceeds_max'],
    'no call sign (DEC-64)' => [['vessel.call_sign' => null], 'vessel.call_sign'],
    'call sign of 11 characters' => [['vessel.call_sign' => str_repeat('A', 11)], 'vessel.call_sign'],
    'no carrier voyage number (DEC-64)' => [['carrier_voyage_number' => null], 'carrier_voyage_number'],
    'carrier voyage number of 18 characters' => [['carrier_voyage_number' => str_repeat('1', 18)], 'carrier_voyage_number'],
]);

it('stores the carrier voyage number trimmed and in upper case', function () {
    createRequest(requestBody(['carrier_voyage_number' => '  012e ']))
        ->assertCreated()
        ->assertJsonPath('carrier_voyage_number', '012E');

    expect(BerthingRequest::query()->sole()->carrier_voyage_number)->toBe('012E');
});

it('refuses a second open request of the vessel with the same voyage number with 409, audited as REJECTED_ATTEMPT (DEC-64)', function () {
    createRequest(requestBody(['carrier_voyage_number' => '012E', 'requested_eta' => '2026-12-05T06:00:00Z']))->assertCreated();
    $vessel = Vessel::query()->sole();
    $before = storedRows();

    createRequest(requestBody(['carrier_voyage_number' => '012e', 'requested_eta' => '2026-12-20T06:00:00Z']))
        ->assertStatus(409)
        ->assertJsonPath('code', 'CONFLICT')
        ->assertJsonPath('detail', __('errors.berthing_requests.voyage_taken'))
        ->assertJsonPath('message_key', 'errors.berthing_requests.voyage_taken');

    $row = AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->sole();

    expect(storedRows())->toBe([...$before, 'audit' => $before['audit'] + 1])
        ->and($row->entity_type)->toBe('vessels')
        ->and($row->entity_id)->toBe($vessel->id)
        ->and($row->after_state)->toMatchArray(['status' => 409, 'reason' => 'voyage_taken']);
});

it('frees the voyage number once the earlier request is closed, and never blocks another vessel', function () {
    createRequest(requestBody(['carrier_voyage_number' => '012E', 'requested_eta' => '2026-12-05T06:00:00Z']))->assertCreated();

    createRequest(requestBody(['carrier_voyage_number' => '012E', 'vessel.imo_number' => '9176187', 'vessel.call_sign' => 'SUOT']))->assertCreated();

    BerthingRequest::query()->whereHas('vessel', fn ($query) => $query->where('imo_number', NEW_IMO))->toBase()->update(['status' => BerthingRequestStatus::Cancelled->value]);

    createRequest(requestBody(['carrier_voyage_number' => '012E', 'requested_eta' => '2026-12-20T06:00:00Z']))->assertCreated();

    expect(BerthingRequest::query()->where('carrier_voyage_number', '012E')->count())->toBe(3);
});

it('refuses two lines with the same cargo type and operation', function () {
    createRequest(requestBody(['cargo' => [grainLine(), grainLine()]]))
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['cargo.1.cargo_type_id' => ['errors.berthing_requests.cargo_line_duplicate']]);
});

it('refuses a cargo type the terminal does not handle', function () {
    $other = CargoType::factory()->create();

    createRequest(requestBody(['cargo' => [grainLine(), grainLine(cargoTypeId: $other->id)]]))
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['cargo.1.cargo_type_id' => ['errors.berthing_requests.cargo_type_not_handled']]);

    expect(Vessel::query()->count())->toBe(0);
});

it('refuses an inactive terminal', function () {
    $this->terminal->update(['is_active' => false]);

    createRequest(requestBody())
        ->assertUnprocessable()
        ->assertJsonPath('errors.requested_terminal_id', ['errors.berthing_requests.terminal_inactive'])
        ->assertJsonPath('detail', __('errors.berthing_requests.terminal_inactive'));

    expect(Vessel::query()->count())->toBe(0);
});

it('requires cargo and refuses a container count for a vessel that is not a container ship', function () {
    createRequest(requestBody(['vessel.vessel_type_id' => $this->bulkType->id, 'loading_container_count' => 0]))
        ->assertUnprocessable()
        ->assertJsonPath('errors', [
            'cargo' => ['errors.berthing_requests.cargo_required'],
            'loading_container_count' => ['errors.berthing_requests.loading_count_not_container'],
        ]);

    createRequest(requestBody(['vessel.vessel_type_id' => $this->bulkType->id, 'cargo' => [grainLine()]]))->assertCreated();
});

it('checks the stored vessel type and draft, not the sent ones', function () {
    Vessel::factory()->create(['imo_number' => NEW_IMO, 'vessel_type_id' => $this->bulkType->id, 'max_draft' => 11.00]);

    createRequest(requestBody(['arrival_draft' => 12.00]))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['arrival_draft', 'cargo']]);
});

it('accepts an ETA exactly 6 hours old and refuses an older one', function () {
    createRequest(requestBody(['requested_eta' => '2026-12-01T01:59:59Z']))
        ->assertUnprocessable()
        ->assertJsonPath('errors.requested_eta', ['errors.berthing_requests.eta_too_old']);

    createRequest(requestBody(['requested_eta' => '2026-12-01T02:00:00Z']))->assertCreated();
});

it('refuses a second open request of the vessel within 48 hours on any terminal with 409, audited as REJECTED_ATTEMPT', function (string $secondEta) {
    createRequest(requestBody(['requested_eta' => '2026-12-05T06:00:00Z']))->assertCreated();
    $vessel = Vessel::query()->sole();
    $other = Terminal::factory()->create(['is_active' => true]);
    $before = storedRows();

    createRequest(requestBody(['requested_eta' => $secondEta, 'requested_terminal_id' => $other->id]))
        ->assertStatus(409)
        ->assertJsonPath('code', 'CONFLICT')
        ->assertJsonPath('detail', __('errors.berthing_requests.vessel_has_open_request', ['hours' => 48]))
        ->assertJsonPath('message_key', 'errors.berthing_requests.vessel_has_open_request');

    $row = AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->sole();

    expect(storedRows())->toBe([...$before, 'audit' => $before['audit'] + 1])
        ->and($row->entity_type)->toBe('vessels')
        ->and($row->entity_id)->toBe($vessel->id)
        ->and($row->actor_id)->toBe($this->staff->id)
        ->and($row->after_state)->toMatchArray(['status' => 409, 'reason' => 'vessel_has_open_request']);
})->with([
    'same time' => '2026-12-05T06:00:00Z',
    '48 hours later' => '2026-12-07T06:00:00Z',
    '48 hours earlier' => '2026-12-03T06:00:00Z',
]);

it('allows the next call of the vessel when its arrival is more than 48 hours away', function () {
    createRequest(requestBody(['requested_eta' => '2026-12-05T06:00:00Z']))->assertCreated();

    createRequest(requestBody(['requested_eta' => '2026-12-07T06:00:01Z']))->assertCreated();

    expect(BerthingRequest::query()->count())->toBe(2);
});

it('blocks or not by the status of the earlier request', function (BerthingRequestStatus $status, int $expected) {
    $vessel = Vessel::factory()->create(['imo_number' => NEW_IMO, 'vessel_type_id' => $this->containerType->id, 'max_draft' => 13.50]);
    BerthingRequest::factory()->create([
        'vessel_id' => $vessel->id, 'requested_terminal_id' => $this->terminal->id, 'submitted_by' => $this->staff->id,
        'requested_eta' => '2026-12-05 06:00:00', 'status' => $status,
    ]);

    createRequest(requestBody(['requested_eta' => '2026-12-05T06:00:00Z']))->assertStatus($expected);
})->with(function () {
    $free = [BerthingRequestStatus::Completed, BerthingRequestStatus::Rejected, BerthingRequestStatus::Cancelled, BerthingRequestStatus::PlanCancelled];

    foreach (BerthingRequestStatus::cases() as $status) {
        yield $status->value => [$status, in_array($status, $free, true) ? 201 : 409];
    }
});

it('takes the same-call window from the port setting', function () {
    PortSetting::query()->where('setting_key', PortSettingBerthingRules::SAME_CALL_WINDOW_KEY)->update(['setting_value' => '24']);
    createRequest(requestBody(['requested_eta' => '2026-12-05T06:00:00Z']))->assertCreated();

    createRequest(requestBody(['requested_eta' => '2026-12-06T06:00:00Z']))
        ->assertStatus(409)
        ->assertJsonPath('detail', __('errors.berthing_requests.vessel_has_open_request', ['hours' => 24]))
        ->assertJsonPath('message_key', 'errors.berthing_requests.vessel_has_open_request');

    createRequest(requestBody(['requested_eta' => '2026-12-06T06:00:01Z']))->assertCreated();
});

it('takes the past tolerance of the ETA from the port setting', function () {
    PortSetting::query()->where('setting_key', PortSettingBerthingRules::ETA_PAST_TOLERANCE_KEY)->update(['setting_value' => '0']);

    createRequest(requestBody(['requested_eta' => '2026-12-01T07:59:59Z']))
        ->assertUnprocessable()
        ->assertJsonPath('errors.requested_eta', ['errors.berthing_requests.eta_too_old']);

    createRequest(requestBody(['requested_eta' => '2026-12-01T08:00:00Z']))->assertCreated();
});

it('answers 503 and stores nothing when a berthing setting is missing or invalid', function (string $key, ?string $value) {
    $setting = PortSetting::query()->where('setting_key', $key);
    $value === null ? $setting->delete() : $setting->update(['setting_value' => $value]);
    $before = storedRows();

    createRequest(requestBody())->assertStatus(503)->assertJsonPath('code', 'SERVICE_UNAVAILABLE');

    expect(storedRows())->toBe($before);
})->with([
    'no window row' => [PortSettingBerthingRules::SAME_CALL_WINDOW_KEY, null],
    'no tolerance row' => [PortSettingBerthingRules::ETA_PAST_TOLERANCE_KEY, null],
    'window not a number' => [PortSettingBerthingRules::SAME_CALL_WINDOW_KEY, '48h'],
    'window below its min' => [PortSettingBerthingRules::SAME_CALL_WINDOW_KEY, '0'],
    'window above its max' => [PortSettingBerthingRules::SAME_CALL_WINDOW_KEY, '169'],
    'negative tolerance' => [PortSettingBerthingRules::ETA_PAST_TOLERANCE_KEY, '-1'],
    'tolerance above its max' => [PortSettingBerthingRules::ETA_PAST_TOLERANCE_KEY, '73'],
]);

it('refuses to write the first history row outside a transaction or for a request that is not SUBMITTED', function () {
    $submitted = (new BerthingRequest)->forceFill(['status' => BerthingRequestStatus::Submitted]);
    $completed = (new BerthingRequest)->forceFill(['status' => BerthingRequestStatus::Completed]);
    $transitions = app(BerthingRequestTransitions::class);

    expect(fn () => DB::transaction(fn () => $transitions->recordCreation($completed, $this->staff)))
        ->toThrow(LogicException::class, 'A new berthing request starts as SUBMITTED.');

    // Close the transaction the test wraps itself in, then reopen it for afterEach.
    DB::rollBack();

    expect(fn () => $transitions->recordCreation($submitted, $this->staff))
        ->toThrow(LogicException::class, 'The history row is written in the same transaction as the request.');

    DB::beginTransaction();
});

it('stores the EGMSW trip number with its external system and refuses it a second time', function () {
    createRequest(requestBody(['egmsw_trip_number' => 'TRIP-1']))
        ->assertCreated()
        ->assertJsonPath('egmsw_trip_number', 'TRIP-1');

    expect(BerthingRequest::query()->sole()->external_system_id)->toBe($this->egmsw->id);

    createRequest(requestBody(['egmsw_trip_number' => 'TRIP-1', 'requested_eta' => '2026-12-20T06:00:00Z']))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['egmsw_trip_number']]);
});

it('never answers 500 for an ETA at the end of the calendar', function (string $eta) {
    $status = createRequest(requestBody(['requested_eta' => $eta]))->status();

    expect($status)->toBeIn([201, 422]);
})->with(['9999-12-31T10:00:00Z', '9999-12-31T23:00:00-05:00']);

it('answers 422 with a readable message when the trip number is taken after validation', function () {
    createRequest(requestBody(['egmsw_trip_number' => 'TRIP-1']))->assertCreated();
    $data = requestBody(['egmsw_trip_number' => 'TRIP-1', 'requested_eta' => '2026-12-20T06:00:00Z']);

    // The service without the Form Request: what a request that passed validation a moment too early meets.
    expect(fn () => app(BerthingRequestService::class)->create($data, $this->staff, 'POST x'))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toBe(['egmsw_trip_number' => ['errors.berthing_requests.trip_number_taken']]);
        });
});

it('answers 503 for a trip number when the EGMSW reference row is missing', function () {
    $this->egmsw->delete();
    $before = storedRows();

    createRequest(requestBody(['egmsw_trip_number' => 'TRIP-1']))->assertStatus(503)->assertJsonPath('code', 'SERVICE_UNAVAILABLE');

    expect(storedRows())->toBe($before);
});

it('stores nothing when a later write of the transaction fails', function () {
    $this->mock(BerthingRequestTransitions::class)->shouldReceive('recordCreation')->andThrow(new RuntimeException('history failed'));
    $before = storedRows();

    createRequest(requestBody(['cargo' => [grainLine()]]))->assertStatus(500);

    expect(storedRows())->toBe($before);
});

it('uses the stored vessel when the IMO was created after the first look', function () {
    $stored = Vessel::factory()->create(['imo_number' => NEW_IMO, 'vessel_type_id' => $this->containerType->id]);
    $stored->delete();
    $taken = false;

    // Another request commits the IMO right after the lookup found nothing.
    DB::listen(function (QueryExecuted $query) use ($stored, &$taken): void {
        if (! $taken && str_starts_with($query->sql, 'select `id` from `vessels` where `imo_number`')) {
            $taken = true;
            DB::table('vessels')->insert(Arr::except($stored->getAttributes(), ['updated_at']));
        }
    });

    $vessel = app(VesselRegistry::class)->transactionWithVessel(requestBody()['vessel'], $this->staff->id, fn (Vessel $vessel): Vessel => $vessel);

    expect($taken)->toBeTrue()
        ->and($vessel->id)->toBe($stored->id)
        ->and(Vessel::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('entity_type', 'vessels')->exists())->toBeFalse();
});

it('refuses a request without a session with 401', function () {
    $this->postJson('/api/v1/berthing-requests', requestBody())->assertUnauthorized();
});

it('refuses a role without berthing-requests.manage with 403', function (Role $role) {
    $this->actingAs(makeUserWithRole($role), 'web')->postJson('/api/v1/berthing-requests', requestBody())
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    expect(BerthingRequest::query()->count())->toBe(0);
})->with([Role::PortGm, Role::TerminalOfficer, Role::MarineSafetyOfficer]);
