<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * A DEMO tide constituent set for the demo port (P2-F5, Q9), read from `database/seeders/data/damietta-demo-tide-set.json`,
 * so the P-59 activation can be tried before the AI Team delivers the real constants (AI-021). Its amplitudes and
 * phases are placeholders, not Damietta's constants; the label starts with `DEMO-`. It is loaded only when demo seeding
 * is on, and inactive, with the datum of the demo port (`LAT`).
 */
class DemoTideSetSeeder extends Seeder
{
    public const string FILE = 'seeders/data/damietta-demo-tide-set.json';

    public function run(): void
    {
        DemoPortSeeder::ensureAllowed();

        TideConstituentSetSeeder::load(database_path(self::FILE));
    }
}
