<?php

use App\Modules\Access\Models\User;
use App\Modules\MasterData\Models\ConstraintType;
use App\Modules\MasterData\Models\SafetyConstraint;
use App\Modules\MasterData\Services\SafetyConstraintService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * P2-F5 lock proof, the same technique as ProductivityProfileConcurrencyTest: every safety constraint write locks its
 * constraint type row before the overlap check, so two requests cannot both pass it. A second connection holds that
 * lock, so the write must wait (cut to one second, ending in "Lock wait timeout", which proves it waited) and writes
 * nothing. Runs on committed data, because another connection cannot see uncommitted rows; the rows are deleted afterwards.
 */

beforeEach(function () {
    useSchemaDatabase();
    config(['database.connections.mysql_b' => config('database.connections.mysql')]);
    DB::purge('mysql_b');
});

afterEach(function () {
    DB::connection('mysql_b')->rollBack();
    DB::disconnect('mysql_b');
    DB::statement('SET SESSION innodb_lock_wait_timeout = 50');

    if (isset($this->type)) {
        SafetyConstraint::query()->where('constraint_type_id', $this->type->id)->delete();
        $this->type->delete();
    }

    if (isset($this->actor)) {
        $this->actor->delete();
    }

    DB::disconnect();
});

it('waits for the lock on the constraint type before it checks and adds a constraint', function () {
    $this->type = ConstraintType::factory()->create();
    $this->actor = User::factory()->create();

    $other = DB::connection('mysql_b');
    $other->beginTransaction();
    $other->select('select id from constraint_types where id = ? for update', [$this->type->id]);

    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

    expect(fn () => app(SafetyConstraintService::class)->create([
        'constraint_type_id' => $this->type->id,
        'value' => 25,
        'active_from' => '2027-01-01T00:00:00Z',
    ], $this->actor->id))->toThrow(QueryException::class, 'Lock wait timeout');

    expect(SafetyConstraint::query()->where('constraint_type_id', $this->type->id)->count())->toBe(0);
});
