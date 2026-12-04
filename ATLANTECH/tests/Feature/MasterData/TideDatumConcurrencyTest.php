<?php

use App\Modules\Environment\Models\TideConstituent;
use App\Modules\Environment\Models\TideConstituentSet;
use App\Modules\Environment\Services\TideConstituentSetService;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Services\BerthService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * P2-F5 lock proofs for the tide datum, the same technique as ProductivityProfileConcurrencyTest: a second connection
 * holds a lock and the write must wait (cut to one second, ending in "Lock wait timeout", which proves it waited) and
 * writes nothing. (1) A berth write reads the active set under a shared lock, so it waits for an activation in
 * progress and then compares with the new set. (2) An activation locks the set that is active now, so two activations
 * cannot both pass. Runs on committed data; the rows are deleted afterwards.
 */

beforeEach(function () {
    useSchemaDatabase();
    config(['database.connections.mysql_b' => config('database.connections.mysql')]);
    DB::purge('mysql_b');
    $this->setIds = [];
});

afterEach(function () {
    DB::connection('mysql_b')->rollBack();
    DB::disconnect('mysql_b');
    DB::statement('SET SESSION innodb_lock_wait_timeout = 50');

    TideConstituent::query()->whereIn('constituent_set_id', $this->setIds)->delete();
    TideConstituentSet::query()->whereKey($this->setIds)->delete();

    if (isset($this->terminal)) {
        Terminal::query()->whereKey($this->terminal->id)->delete();
    }

    DB::disconnect();
});

it('makes a berth write wait while an activation holds the tide sets', function () {
    $set = TideConstituentSet::factory()->create(['datum_reference' => 'LAT', 'is_active' => false]);
    $this->setIds[] = $set->id;
    $this->terminal = Terminal::factory()->create(['is_active' => true]);

    $other = DB::connection('mysql_b');
    $other->beginTransaction();
    $other->select('select id from tide_constituent_sets where id = ? for update', [$set->id]);

    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

    expect(fn () => app(BerthService::class)->create([
        'code' => 'LOCK-'.$set->id,
        'length' => 300,
        'water_depth' => 14,
        'depth_datum' => 'LAT',
        'max_vessel_loa' => 280,
        'terminal_ids' => [$this->terminal->id],
    ], 1))->toThrow(QueryException::class, 'Lock wait timeout');

    expect(Berth::query()->where('code', 'LOCK-'.$set->id)->exists())->toBeFalse();
});

it('makes an activation wait for the lock on the set that is active now', function () {
    $active = TideConstituentSet::factory()->create(['datum_reference' => 'LAT', 'is_active' => true]);
    $next = TideConstituentSet::factory()->create(['datum_reference' => 'LAT', 'is_active' => false]);
    TideConstituent::factory()->create(['constituent_set_id' => $next->id, 'constituent_code' => 'M2']);
    $this->setIds = [$active->id, $next->id];

    $other = DB::connection('mysql_b');
    $other->beginTransaction();
    $other->select('select id from tide_constituent_sets where id = ? for update', [$active->id]);

    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

    expect(fn () => app(TideConstituentSetService::class)->activate($next, 1))->toThrow(QueryException::class, 'Lock wait timeout');

    expect($active->fresh()->is_active)->toBeTrue()
        ->and($next->fresh()->is_active)->toBeFalse();
});
