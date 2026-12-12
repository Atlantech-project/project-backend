<?php

namespace Database\Seeders;

use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\CargoType;
use App\Modules\MasterData\Models\ChannelWaypoint;
use App\Modules\MasterData\Models\NavigationChannel;
use App\Modules\MasterData\Models\PortShift;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\TerminalCargoType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A demo port at the scale of the reference port: the port profile, 8 terminals and the cargo types each handles, 36
 * berths, a channel and three shifts, read from `database/seeders/data/damietta-demo-port.json` (the same fixture AI-015
 * uses). The reference rows are loaded first. Every row is upserted by its code, so a second run changes nothing.
 */
class DemoPortSeeder extends Seeder
{
    /**
     * @var array<string, mixed>
     */
    private array $fixture;

    public function run(): void
    {
        self::ensureAllowed();

        $this->call([ReferenceDataSeeder::class, PortProfileSeeder::class]);

        DB::transaction(function (): void {
            $this->seedOrganizationUnits();
            $this->seedTerminals();
            $this->seedTerminalCargoTypes();
            $this->seedBerths();
            $this->seedChannel();
            $this->seedShifts();
        });
    }

    /**
     * Demo data never reaches a production database unless SEED_DEMO_PORT=true, even when a seeder is run by
     * its class name (`db:seed --class=...`).
     */
    public static function ensureAllowed(): void
    {
        if (! config('seeding.demo_port')) {
            throw new RuntimeException('Demo seeding is off in this environment. Set SEED_DEMO_PORT=true to load the demo port.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function fixture(): array
    {
        return $this->fixture ??= json_decode((string) file_get_contents(database_path('seeders/data/damietta-demo-port.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function seedOrganizationUnits(): void
    {
        foreach (['HARBOUR_AUTHORITY', 'MARINE_SERVICES'] as $unitType) {
            OrganizationUnit::query()->firstOrCreate(['unit_type' => $unitType, 'terminal_id' => null]);
        }
    }

    private function seedTerminals(): void
    {
        foreach ($this->fixture()['terminals'] as $row) {
            $terminal = Terminal::query()->updateOrCreate(['code' => $row['code']], $row + ['is_active' => true]);

            OrganizationUnit::query()->firstOrCreate(['unit_type' => 'TERMINAL', 'terminal_id' => $terminal->id]);
        }
    }

    /**
     * The cargo types each terminal handles (BE-LK1 Q4). A berthing request's cargo line is refused for any other
     * terminal, so without these rows no non-container request can be made on the demo port. Pairs already there are
     * kept.
     */
    private function seedTerminalCargoTypes(): void
    {
        $terminalIds = Terminal::query()->pluck('id', 'code');
        $cargoTypeIds = CargoType::query()->pluck('id', 'code');

        foreach ($this->fixture()['terminal_cargo_types'] as $terminalCode => $cargoCodes) {
            foreach ($cargoCodes as $cargoCode) {
                TerminalCargoType::query()->firstOrCreate([
                    'terminal_id' => $terminalIds[$terminalCode],
                    'cargo_type_id' => $cargoTypeIds[$cargoCode],
                ]);
            }
        }
    }

    private function seedBerths(): void
    {
        $terminalIds = Terminal::query()->pluck('id', 'code');

        foreach ($this->fixture()['berths'] as $row) {
            $berth = Berth::query()->updateOrCreate(
                ['code' => $row['code']],
                collect($row)->except('terminal_codes')->all() + ['depth_datum' => $this->fixture()['depth_datum'], 'status' => 'ACTIVE'],
            );

            $berth->terminals()->syncWithoutDetaching(collect($row['terminal_codes'])->map(fn (string $code) => $terminalIds[$code]));
        }
    }

    private function seedChannel(): void
    {
        $row = $this->fixture()['navigation_channel'];

        $channel = NavigationChannel::query()->updateOrCreate(
            ['name' => $row['name']],
            collect($row)->except('waypoints')->all() + ['is_active' => true],
        );

        foreach ($row['waypoints'] as $index => $waypoint) {
            ChannelWaypoint::query()->updateOrCreate(
                ['channel_id' => $channel->id, 'sequence_order' => $index + 1],
                $waypoint,
            );
        }
    }

    private function seedShifts(): void
    {
        foreach ($this->fixture()['port_shifts'] as $row) {
            PortShift::query()->updateOrCreate(['code' => $row['code']], $row + ['is_active' => true]);
        }
    }
}
