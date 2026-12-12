<?php

use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\SolverRunQueue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * P3-I2 lock proof for one solve at a time (Q12), the same technique as TideDatumConcurrencyTest: a second connection
 * holds the `solver_version` row, so the queue must wait (cut to one second) and writes nothing. Runs on committed data.
 */

beforeEach(function () {
    useSchemaDatabase();
    config(['database.connections.mysql_b' => config('database.connections.mysql')]);
    DB::purge('mysql_b');
    $this->setting = PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
});

afterEach(function () {
    DB::connection('mysql_b')->rollBack();
    DB::disconnect('mysql_b');
    DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
    $this->setting->delete();
    DB::disconnect();
});

it('makes a second solve wait while another one is being queued', function () {
    $other = DB::connection('mysql_b');
    $other->beginTransaction();
    $other->select('select id from port_settings where id = ? for update', [$this->setting->id]);

    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    $runs = SolverRun::query()->count();

    expect(fn () => DB::transaction(fn () => app(SolverRunQueue::class)->queue([Part2Trigger::newRequest([1])], now(), now()->addDay())))
        ->toThrow(QueryException::class, 'Lock wait timeout');

    expect(SolverRun::query()->count())->toBe($runs);
});
