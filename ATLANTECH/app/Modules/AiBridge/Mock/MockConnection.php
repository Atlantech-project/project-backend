<?php

namespace App\Modules\AiBridge\Mock;

use App\Modules\AiBridge\Enums\AiJobType;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The database connection a mock worker writes through: the MySQL account of its real worker (`w_part1` ... `w_validate`,
 * P3-I5, DEC-08), so the mock can write only what that worker may (CT-15) and a wrong column fails here and not in P6-R1.
 *
 * The account is used when its password is set (`WORKER_*_PASSWORD`). Without it, and always in the test suite (which runs in
 * one transaction on the default connection), the default connection is used and the grants are not exercised; that is
 * logged once so a demo machine without the accounts is not mistaken for a checked one.
 */
class MockConnection
{
    private bool $warned = false;

    public function for(AiJobType $jobType): ConnectionInterface
    {
        $account = $this->account($jobType);
        $password = (string) config("services.ai_workers.db_passwords.{$account}", '');

        if ($password === '' || app()->runningUnitTests()) {
            $this->warnOnce();

            return DB::connection();
        }

        $name = "mock_{$account}";

        if (config("database.connections.{$name}") === null) {
            config(["database.connections.{$name}" => [
                ...config('database.connections.'.config('database.default')),
                'username' => $account,
                'password' => $password,
            ]]);
        }

        return DB::connection($name);
    }

    public function account(AiJobType $jobType): string
    {
        return match ($jobType) {
            AiJobType::Part1Run => 'w_part1',
            AiJobType::Part2Solve => 'w_part2',
            AiJobType::YardPlacement => 'w_yard',
            AiJobType::BaplieParse => 'w_edi',
            AiJobType::Validation => 'w_validate',
        };
    }

    private function warnOnce(): void
    {
        if (! $this->warned && ! app()->runningUnitTests()) {
            Log::warning('The mock workers use the default database account: the WORKER_*_PASSWORD values are not set (docs/tasks/P3-I6.md Q2).');
        }

        $this->warned = true;
    }
}
