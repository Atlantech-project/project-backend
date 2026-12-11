<?php

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\MockConnection;

/*
 * P3-I6 Q2: each queue maps to the account of its real worker (DEC-08); the tests themselves always use the default connection.
 */

it('maps every job type to the account of its worker', function () {
    $connection = new MockConnection;

    expect(array_map(fn (AiJobType $type): string => $connection->account($type), AiJobType::cases()))
        ->toBe(['w_part1', 'w_part2', 'w_yard', 'w_edi', 'w_validate']);
});

it('uses the default connection inside the test suite even when the passwords are set', function () {
    config(['services.ai_workers.db_passwords.w_part1' => 'secret']);

    expect((new MockConnection)->for(AiJobType::Part1Run)->getName())->toBe(config('database.default'));
});
