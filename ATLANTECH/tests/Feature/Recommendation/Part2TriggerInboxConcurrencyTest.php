<?php

use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Recommendation\Services\Part2TriggerInbox;
use Illuminate\Support\Facades\DB;

/*
 * P4-K1 lock proof (F1): a caller that holds a request never waits for the solve queue, so it cannot deadlock with the
 * completion router. A second connection holds the queue and every run row. Runs on committed data.
 */

beforeEach(function () {
    useSchemaDatabase();
    config(['database.connections.mysql_b' => config('database.connections.mysql')]);
    DB::purge('mysql_b');
    $this->setting = PortSetting::query()->updateOrCreate(['setting_key' => 'solver_version'], ['setting_value' => 'cp-sat-9', 'value_type' => 'STRING']);
    $this->run = SolverRun::factory()->create(['status' => 'OPTIMAL', 'finished_at' => now()]);
});

afterEach(function () {
    DB::connection('mysql_b')->rollBack();
    DB::disconnect('mysql_b');
    DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
    Part2HeldTrigger::query()->delete();
    $this->run->delete();
    $this->setting->delete();
    DB::disconnect();
});

it('stores a trigger without waiting for the solve queue, and keeps it when the send cannot get the lock', function () {
    $other = DB::connection('mysql_b');
    $other->beginTransaction();
    $other->select('select id from port_settings where id = ? for update', [$this->setting->id]);
    $other->select('select id from solver_runs for update');

    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    $storedInMs = null;

    DB::transaction(function () use (&$storedInMs): void {
        $start = hrtime(true);
        app(Part2TriggerInbox::class)->submit(Part2Trigger::newRequest([1]));
        $storedInMs = (hrtime(true) - $start) / 1e6;
    });

    expect($storedInMs)->toBeLessThan(1000)
        ->and(Part2HeldTrigger::query()->count())->toBe(1);

    $other->rollBack();
    app(Part2TriggerInbox::class)->sendHeld();

    // Request 1 does not exist, so the trigger is taken and dropped: the queue is free again.
    expect(Part2HeldTrigger::query()->count())->toBe(0);
});

it('lets a caller store a trigger while another one is being sent', function () {
    $held = Part2HeldTrigger::factory()->create();
    $other = DB::connection('mysql_b');
    $other->beginTransaction();
    $other->table('part2_held_triggers')->where('id', $held->id)->delete();

    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    DB::beginTransaction();
    Part2HeldTrigger::fromTrigger(Part2Trigger::newRequest([2]))->save();
    DB::commit();

    expect(Part2HeldTrigger::query()->where('id', '>', $held->id)->count())->toBe(1);
});
