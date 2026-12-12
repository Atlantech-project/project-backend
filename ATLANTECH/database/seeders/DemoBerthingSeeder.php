<?php

namespace Database\Seeders;

use App\Modules\Access\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demo berthing requests and one BAPLIE manifest (BE-DS1, Frontend Sprint 5 note item 4), so P-34, P-36, P-31 and P-33
 * show data on a fresh demo backend. Four requests, one per office status, submitted by `port.staff`:
 *
 * - SUBMITTED: a container ship for DCT.
 * - NEEDS_REVISION: a bulk carrier for GRAIN with a dry bulk cargo line, returned with a reason.
 * - PRELIMINARY_APPROVED: a container ship for DIPCO with an ACTIVE, parsed BAPLIE file of six containers; one line has
 *   no full/empty value, so its customs approval is refused by the manifest gate (P3-H8).
 * - CUSTOMS_APPROVED: a container ship for DCHC with no BAPLIE file (the gate passes without one). No Part 1 run is
 *   seeded: the request shows as waiting for its entry window.
 *
 * Rows are written directly (no events, no audit, no AI jobs). Needs `DemoPortSeeder` and `DemoPeopleSeeder`. A request
 * already there for the same vessel and voyage is left as it is, so a second run adds nothing. ETAs are counted from
 * the day of the run.
 */
class DemoBerthingSeeder extends Seeder
{
    private const string STAFF_USERNAME = 'port.staff';

    /**
     * @var list<array<string, mixed>>
     */
    private const array VESSELS = [
        ['imo_number' => '9468293', 'name' => 'Delta Hope', 'type' => 'CONTAINER', 'loa' => 299.90, 'beam' => 48.20, 'max_draft' => 14.50, 'call_sign' => 'SUDH4', 'flag_state' => 'EG'],
        ['imo_number' => '9317705', 'name' => 'Nile Grain', 'type' => 'BULK_CARRIER', 'loa' => 229.00, 'beam' => 32.26, 'max_draft' => 14.10, 'call_sign' => 'SUNG7', 'flag_state' => 'EG'],
        ['imo_number' => '9622150', 'name' => 'Med Star', 'type' => 'CONTAINER', 'loa' => 334.00, 'beam' => 45.80, 'max_draft' => 15.00, 'call_sign' => '3FMS2', 'flag_state' => 'PA'],
        ['imo_number' => '9781011', 'name' => 'Aurora Bay', 'type' => 'CONTAINER', 'loa' => 260.00, 'beam' => 37.30, 'max_draft' => 12.80, 'call_sign' => '9HAB5', 'flag_state' => 'MT'],
    ];

    /**
     * Each request walks its status path from SUBMITTED; `eta_days` is counted from the day of the run.
     *
     * @var list<array<string, mixed>>
     */
    private const array REQUESTS = [
        [
            'imo' => '9468293', 'terminal' => 'DCT', 'voyage' => '041E', 'eta_days' => 3, 'arrival_draft' => 13.20,
            'previous_port' => 'GRPIR', 'next_port' => 'TRMER', 'block_coefficient' => 0.680, 'gross_tonnage' => 94500,
            'deadweight_tonnes' => 108000, 'loading_container_count' => 650,
            'path' => [['SUBMITTED', null]],
        ],
        [
            'imo' => '9317705', 'terminal' => 'GRAIN', 'voyage' => '18N', 'eta_days' => 5, 'arrival_draft' => 12.60,
            'previous_port' => 'UAODS', 'next_port' => null, 'block_coefficient' => 0.840, 'gross_tonnage' => 40100,
            'deadweight_tonnes' => 75000, 'loading_container_count' => null,
            'cargo' => [['DRY_BULK', 'DISCHARGE', 42000, 'TONNES']],
            'path' => [['SUBMITTED', null], ['NEEDS_REVISION', 'The arrival draft does not match the loading plan. Check it and resubmit.']],
        ],
        [
            'imo' => '9622150', 'terminal' => 'DIPCO', 'voyage' => '112W', 'eta_days' => 2, 'arrival_draft' => 14.10,
            'previous_port' => 'ITGOA', 'next_port' => 'SAJED', 'block_coefficient' => 0.650, 'gross_tonnage' => 153000,
            'deadweight_tonnes' => 156000, 'loading_container_count' => 900,
            'path' => [['SUBMITTED', null], ['PRELIMINARY_APPROVED', null]],
            'baplie' => true,
        ],
        [
            'imo' => '9781011', 'terminal' => 'DCHC', 'voyage' => '07S', 'eta_days' => 1, 'arrival_draft' => 11.90,
            'previous_port' => 'CYLMS', 'next_port' => 'LBBEY', 'block_coefficient' => 0.700, 'gross_tonnage' => 54000,
            'deadweight_tonnes' => 68000, 'loading_container_count' => 300,
            'path' => [['SUBMITTED', null], ['PRELIMINARY_APPROVED', null], ['CUSTOMS_APPROVED', null]],
        ],
    ];

    /**
     * The manifest of the PRELIMINARY_APPROVED request: [container number (ISO 6346, valid check digit), size type,
     * full/empty (null = missing), weight kg, bay, row, tier].
     *
     * @var list<array{string, string, ?string, int, int, int, int}>
     */
    private const array MANIFEST = [
        ['MSCU1234566', '22G1', 'FULL', 21500, 1, 1, 82],
        ['MSCU2345672', '22G1', 'FULL', 18750, 1, 2, 82],
        ['MEDU3456785', '42G1', 'EMPTY', 3800, 3, 1, 84],
        ['TGHU4567896', '42R1', 'FULL', 27300, 3, 2, 84],
        ['CAIU5678902', '45G1', null, 24100, 5, 1, 86],
        ['MSCU6789016', '22G1', 'FULL', 22900, 5, 2, 86],
    ];

    public function run(): void
    {
        DemoPortSeeder::ensureAllowed();

        $staffId = User::query()->where('username', self::STAFF_USERNAME)->value('id')
            ?? throw new \RuntimeException('The demo user port.staff is missing. Run DemoPeopleSeeder first.');

        DB::transaction(function () use ($staffId): void {
            $vesselIds = $this->seedVessels();
            $terminalIds = DB::table('terminals')->pluck('id', 'code');

            foreach (self::REQUESTS as $request) {
                $this->seedRequest($request, $vesselIds[$request['imo']], $terminalIds[$request['terminal']], $staffId);
            }
        });
    }

    /**
     * @return array<string, int> Vessel ids by IMO number.
     */
    private function seedVessels(): array
    {
        $typeIds = DB::table('vessel_types')->pluck('id', 'code');

        foreach (self::VESSELS as $vessel) {
            DB::table('vessels')->insertOrIgnore([
                'imo_number' => $vessel['imo_number'],
                'name' => $vessel['name'],
                'vessel_type_id' => $typeIds[$vessel['type']],
                'loa' => $vessel['loa'],
                'beam' => $vessel['beam'],
                'max_draft' => $vessel['max_draft'],
                'call_sign' => $vessel['call_sign'],
                'flag_state' => $vessel['flag_state'],
            ]);
        }

        return DB::table('vessels')->whereIn('imo_number', array_column(self::VESSELS, 'imo_number'))->pluck('id', 'imo_number')->map(intval(...))->all();
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function seedRequest(array $request, int $vesselId, int $terminalId, int $staffId): void
    {
        $exists = DB::table('berthing_requests')->where('vessel_id', $vesselId)->where('carrier_voyage_number', $request['voyage'])->exists();

        if ($exists) {
            return;
        }

        $submittedAt = now()->subDays(2)->startOfHour();
        $status = $request['path'][array_key_last($request['path'])][0];

        $requestId = DB::table('berthing_requests')->insertGetId([
            'vessel_id' => $vesselId,
            'requested_terminal_id' => $terminalId,
            'source' => 'MANUAL',
            'carrier_voyage_number' => $request['voyage'],
            'submitted_by' => $staffId,
            'requested_eta' => now()->addDays($request['eta_days'])->setTime(6, 0),
            'arrival_draft' => $request['arrival_draft'],
            'previous_port' => $request['previous_port'],
            'next_port' => $request['next_port'],
            'block_coefficient' => $request['block_coefficient'],
            'gross_tonnage' => $request['gross_tonnage'],
            'deadweight_tonnes' => $request['deadweight_tonnes'],
            'loading_container_count' => $request['loading_container_count'],
            'status' => $status,
            'created_at' => $submittedAt,
        ]);

        $this->seedCargo($request['cargo'] ?? [], $requestId, $terminalId);

        $from = null;

        foreach ($request['path'] as $step => [$to, $note]) {
            DB::table('berthing_request_status_histories')->insert([
                'berthing_request_id' => $requestId,
                'from_status' => $from,
                'to_status' => $to,
                'changed_by' => $staffId,
                'changed_at' => $submittedAt->copy()->addHours(3 * $step),
                'note' => $note,
            ]);
            $from = $to;
        }

        if ($request['baplie'] ?? false) {
            $this->seedBaplieFile($requestId, $vesselId, $staffId, $submittedAt->copy()->addHours(4));
        }
    }

    /**
     * @param  list<array{string, string, int, string}>  $cargo
     */
    private function seedCargo(array $cargo, int $requestId, int $terminalId): void
    {
        $cargoTypeIds = DB::table('cargo_types')->pluck('id', 'code');

        foreach ($cargo as [$code, $operation, $quantity, $unit]) {
            DB::table('berthing_request_cargos')->insert([
                'berthing_request_id' => $requestId,
                'terminal_id' => $terminalId,
                'cargo_type_id' => $cargoTypeIds[$code],
                'operation' => $operation,
                'quantity' => $quantity,
                'quantity_unit' => $unit,
            ]);
        }
    }

    /**
     * An ACTIVE, parsed file with its finished parse run and manifest lines. The stored file itself is not written:
     * nothing reads it after the parse.
     */
    private function seedBaplieFile(int $requestId, int $vesselId, int $staffId, \DateTimeInterface $uploadedAt): void
    {
        $fileId = DB::table('baplie_files')->insertGetId([
            'vessel_id' => $vesselId,
            'berthing_request_id' => $requestId,
            'uploaded_by' => $staffId,
            'file_hash_sha256' => hash('sha256', "demo-baplie-{$requestId}"),
            'storage_path' => "{$requestId}/demo-med-star-112w.edi",
            'parse_status' => 'PARSED',
            'status' => 'ACTIVE',
            'uploaded_at' => $uploadedAt,
        ]);

        DB::table('baplie_parse_runs')->insert([
            'baplie_file_id' => $fileId,
            'source' => 'FILE',
            'triggered_by' => $staffId,
            'status' => 'DONE',
            'outcome' => 'PARSED',
            'container_count' => count(self::MANIFEST),
            'worker_version' => 'demo-seed',
            'queued_at' => $uploadedAt,
            'started_at' => $uploadedAt,
            'finished_at' => $uploadedAt,
            'result_handled_at' => $uploadedAt,
        ]);

        $sizeTypeIds = DB::table('container_size_types')->pluck('id', 'code');

        foreach (self::MANIFEST as [$number, $sizeType, $fullEmpty, $weight, $bay, $row, $tier]) {
            DB::table('containers')->insertOrIgnore(['container_number' => $number, 'size_type_id' => $sizeTypeIds[$sizeType]]);

            DB::table('container_manifest_entries')->insert([
                'baplie_file_id' => $fileId,
                'container_id' => DB::table('containers')->where('container_number', $number)->value('id'),
                'full_empty' => $fullEmpty,
                'weight_kg' => $weight,
                'stowage_bay' => $bay,
                'stowage_row' => $row,
                'stowage_tier' => $tier,
                'port_of_load' => 'ITGOA',
                'port_of_discharge' => 'EGDAM',
            ]);
        }
    }
}
