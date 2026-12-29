<?php

use App\Modules\Access\Enums\Role;
use App\Modules\MasterData\Models\Tugboat;
use App\Modules\Plan\Models\OperationalPlan;
use App\Modules\Plan\Services\PlanConfirmation;
use App\Modules\Recommendation\Models\Recommendation;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Shared\Enums\ResourceKind;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Shared\Support\VersionToken;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;

/*
 * P4-L1 lock proof: "two people can never book the same resource". A second PHP process holds an open transaction while the
 * confirmation runs here, so the confirmation really waits and then goes on. Runs on committed data, because the other process
 * cannot see uncommitted rows; the tables that were empty before the test are emptied again afterwards.
 */

beforeEach(function () {
    useSchemaDatabase();
    $this->emptyTables = collect(DB::select('select table_name as name from information_schema.tables where table_schema = database() and table_type = ?', ['BASE TABLE']))
        ->pluck('name')->filter(fn (string $table): bool => DB::table($table)->doesntExist())->values()->all();
    usePortProfile();
    $this->staff = makeUserWithRole(Role::PortStaff);
});

afterEach(function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($this->emptyTables as $table) {
        DB::table($table)->delete();
    }
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::disconnect();
});

/**
 * Another process that runs `$before` in a transaction, says it is ready, waits, runs `$after` and commits. Returns once the
 * process holds its locks.
 *
 * @param  list<string>  $before
 * @param  list<string>  $after
 */
function otherSession(array $before, array $after = []): InvokedProcess
{
    $script = <<<'PHP'
        [$dsn, $user, $password, $before, $after] = json_decode(base64_decode($argv[1]), true);
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->beginTransaction();
        foreach ($before as $sql) { $pdo->query($sql)->closeCursor(); }
        echo 'ready';
        usleep(800000);
        foreach ($after as $sql) { $pdo->query($sql)->closeCursor(); }
        $pdo->commit();
        echo ' committed';
        PHP;
    $database = config('database.connections.mysql');
    $input = [
        "mysql:host={$database['host']};port={$database['port']};dbname={$database['database']}",
        $database['username'], (string) $database['password'], $before, $after,
    ];

    $process = Process::start([PHP_BINARY, '-r', $script, base64_encode(json_encode($input))]);
    $deadline = microtime(true) + 10;

    while (! str_contains($process->output(), 'ready') && microtime(true) < $deadline) {
        usleep(20_000);
    }

    expect($process->output().$process->errorOutput())->toBe('ready');

    return $process;
}

function refusalOf(Recommendation $version, RecommendationOption $option): ?ApiProblemException
{
    try {
        app(PlanConfirmation::class)->confirm($version->berthingRequest, VersionToken::of($version), $option->id, test()->staff, 'POST /x');
    } catch (ApiProblemException $refusal) {
        return $refusal;
    }

    return null;
}

/**
 * The statements with which another confirmation books one resource of `$option`, without its commit.
 *
 * @return list<string>
 */
function bookingOf(RecommendationOption $option, string $kind, int $resourceId): array
{
    [$table, $key, $columns, $values] = match ($kind) {
        'BERTH' => ['berths', 'id', 'berth_id', $resourceId],
        'TUG' => ['tugboats', 'id', 'tugboat_id', $resourceId],
        // A PILOT component names nobody: the pilot is the one of the plan's option.
        'PILOT' => ['pilot_profiles', 'user_id', 'assigned_user_id', 'NULL'],
    };
    $requestId = $option->recommendation->berthing_request_id;
    $staffId = test()->staff->id;

    return [
        "SELECT * FROM {$table} WHERE {$key} = {$resourceId} FOR UPDATE",
        "INSERT INTO operational_plans (berthing_request_id, recommendation_id, recommendation_option_id, confirmed_by) VALUES ({$requestId}, {$option->recommendation_id}, {$option->id}, {$staffId})",
        "INSERT INTO plan_components (operational_plan_id, component_type, {$columns}, planned_start, planned_end) VALUES (LAST_INSERT_ID(), '{$kind}', {$values}, '2027-03-10 09:00:00', '2027-03-10 10:00:00')",
    ];
}

/**
 * The statements of a solve that replaces `$version` (CT-10 v1.3), with an option that uses `$tugId`.
 *
 * @return list<string>
 */
function replacementOf(Recommendation $version, RecommendationOption $option, int $tugId): array
{
    return [
        "UPDATE recommendations SET status = 'REPLACED' WHERE id = {$version->id} AND status IN ('PENDING_REVIEW', 'MODIFIED_BY_STAFF')",
        "INSERT INTO recommendations (solver_run_id, berthing_request_id, terminal_id, entry_window_proposal_id, generated_at) VALUES ({$version->solver_run_id}, {$version->berthing_request_id}, {$version->terminal_id}, {$version->entry_window_proposal_id}, now())",
        "INSERT INTO recommendation_options (recommendation_id, terminal_id, option_rank, berth_id, planned_start, planned_end, service_time_method, service_time_p50_hours) VALUES (LAST_INSERT_ID(), {$version->terminal_id}, 1, {$option->berth_id}, '2027-03-10 08:00:00', '2027-03-10 16:00:00', 'FORMULA', 8)",
        "INSERT INTO recommendation_option_tugs (option_id, tugboat_id) VALUES (LAST_INSERT_ID(), {$tugId})",
    ];
}

it('waits for another confirmation of the same resource, sees its booking and refuses', function (string $kind) {
    $shared = ['BERTH' => [], 'PILOT' => ['pilot_user_id' => rosteredPilot()->user_id], 'TUG' => []][$kind];
    $tug = rosteredTug();
    $first = confirmableOption(recommendedRequest($this->staff), 1, $shared, $kind === 'TUG' ? [$tug] : null);
    $version = recommendedRequest($this->staff);
    $second = confirmableOption($version, 1, $kind === 'BERTH' ? ['berth_id' => $first->berth_id] : $shared, $kind === 'TUG' ? [$tug] : null);
    $resourceId = ['BERTH' => $first->berth_id, 'PILOT' => $first->pilot_user_id, 'TUG' => $tug->id][$kind];

    $other = otherSession(bookingOf($first, $kind, $resourceId));
    $startedAt = microtime(true);
    $refusal = refusalOf($version, $second);

    expect(microtime(true) - $startedAt)->toBeGreaterThan(0.4)
        ->and($other->wait()->output())->toBe('ready committed')
        ->and($refusal?->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and($refusal->extensions['resources'])->toBe([['type' => ResourceKind::from($kind)->value, 'id' => $resourceId]])
        ->and(OperationalPlan::query()->pluck('recommendation_id')->all())->toBe([$first->recommendation_id]);
})->with(['BERTH', 'TUG', 'PILOT']);

it('waits for another confirmation of the same request and refuses', function () {
    $version = recommendedRequest($this->staff);
    $option = confirmableOption($version);

    $other = otherSession([
        "SELECT * FROM berthing_requests WHERE id = {$version->berthing_request_id} FOR UPDATE",
        "UPDATE berthing_requests SET status = 'PLAN_CONFIRMED' WHERE id = {$version->berthing_request_id}",
    ]);

    expect(refusalOf($version, $option)?->messageKey)->toBe('errors.recommendations.plan_confirmed')
        ->and($other->wait()->output())->toBe('ready committed');
});

it('refuses with the new version when a solve replaces this one while the confirmation waits', function () {
    $version = recommendedRequest($this->staff);
    $option = confirmableOption($version);

    $other = otherSession(replacementOf($version, $option, Tugboat::query()->sole()->id));
    $refusal = refusalOf($version, $option);

    expect($other->wait()->output())->toBe('ready committed')
        ->and($refusal?->errorCode)->toBe(ErrorCode::VersionConflict)
        ->and($refusal->extensions['current']['id'])->toBe(Recommendation::query()->max('id'))
        ->and(OperationalPlan::query()->count())->toBe(0);
});

it('tries again after a deadlock with a joint solve, and lets the solve finish', function () {
    $tug = rosteredTug();
    $neighbour = recommendedRequest($this->staff);
    $neighbourOption = confirmableOption($neighbour, 1, [], [$tug]);
    $version = recommendedRequest($this->staff);
    $option = confirmableOption($version, 1, [], [$tug]);
    $transactions = 0;
    Event::listen(function (TransactionBeginning $event) use (&$transactions): void {
        $transactions++;
    });

    // The solve has written the neighbour, whose tug this confirmation needs, and then comes to the version it holds.
    $other = otherSession(replacementOf($neighbour, $neighbourOption, $tug->id), replacementOf($version, $option, $tug->id));
    $refusal = refusalOf($version, $option);

    expect($other->wait()->output())->toBe('ready committed')
        ->and($refusal?->errorCode)->toBe(ErrorCode::VersionConflict)
        // The attempt that deadlocked, the second one, and the audit row of the refusal.
        ->and($transactions)->toBe(3)
        ->and(AuditLog::query()->where('action', 'REJECTED_ATTEMPT')->count())->toBe(1);
});

it('keeps a confirmed version out of reach of the guarded update of a solve', function () {
    $version = recommendedRequest($this->staff);
    $option = confirmableOption($version);

    expect(refusalOf($version, $option))->toBeNull()
        ->and(DB::update(replacementOf($version, $option, Tugboat::query()->sole()->id)[0]))->toBe(0)
        ->and($version->fresh()->status->value)->toBe('CONFIRMED');
});
