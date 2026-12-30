<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Plan\Enums\OperationalPlanStatus;
use App\Modules\Realtime\Mobile\MobileEvent;
use App\Modules\Realtime\Mobile\MobilePublisher;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;

/*
 * P5-N2: a change of a confirmed plan's component sends TASK_UPDATED to the users it concerns (CT-06 §2), after the commit.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    $this->travelTo('2027-03-01 08:00:00');
    $this->pilot = makeUserWithRole(Role::MarinePilot);
    $this->master = makeUserWithRole(Role::TugMaster);
    $this->plan = confirmedPlan($this->pilot, $this->master);

    // The sends, as "user:component".
    $this->sent = [];
    $this->mock(MobilePublisher::class)->shouldReceive('publish')->andReturnUsing(function (MobileEvent $event): bool {
        $this->sent[] = "{$event->type->value} {$event->userId}:{$event->entityId}";

        return true;
    });
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

it('tells the new pilot, the old one and the others on the plan when the pilot is replaced', function () {
    $new = makeUserWithRole(Role::MarinePilot);

    $this->plan['pilot']->update(['assigned_user_id' => $new->id]);

    expect($this->sent)->toEqualCanonicalizing([
        "TASK_UPDATED {$this->pilot->id}:{$this->plan['pilot']->id}",
        "TASK_UPDATED {$new->id}:{$this->plan['pilot']->id}",
        "TASK_UPDATED {$this->master->id}:{$this->plan['tug']->id}",
    ]);
});

it('tells the old and the new yard supervisor and nobody else, and labels no other task (P5-M4)', function () {
    $old = makeUserWithRole(Role::TerminalSupervisor);
    $new = makeUserWithRole(Role::TerminalSupervisor);
    $plan = confirmedYardPlan($old->accessScope()->terminalIds[0], $old, $this->pilot, $this->master);
    $this->sent = [];

    $plan['yard']->update(['assigned_user_id' => $new->id]);

    expect($this->sent)->toEqualCanonicalizing([
        "TASK_UPDATED {$old->id}:{$plan['yard']->id}",
        "TASK_UPDATED {$new->id}:{$plan['yard']->id}",
    ])->and(DB::table('task_labels')->get(['plan_component_id', 'user_id', 'label'])->map(fn ($row) => (array) $row)->all())
        ->toBe([['plan_component_id' => $plan['yard']->id, 'user_id' => $old->id, 'label' => 'OVERRIDDEN']]);
});

it('tells only the task\'s own user when its time moves', function () {
    $this->plan['pilot']->update(['planned_start' => '2027-03-02 07:00:00']);

    expect($this->sent)->toBe(["TASK_UPDATED {$this->pilot->id}:{$this->plan['pilot']->id}"]);
});

it('tells the first user of a component that had none', function () {
    $this->plan['pilot']->update(['assigned_user_id' => null]);
    $this->sent = [];

    $this->plan['pilot']->update(['assigned_user_id' => $this->pilot->id]);

    expect($this->sent)->toBe(["TASK_UPDATED {$this->pilot->id}:{$this->plan['pilot']->id}"]);
});

it('waits for the commit and sends nothing after a rollback', function () {
    DB::transaction(function () {
        $this->plan['pilot']->update(['planned_start' => '2027-03-02 07:00:00']);

        expect($this->sent)->toBe([]);
    });
    expect($this->sent)->toHaveCount(1);

    DB::beginTransaction();
    $this->plan['pilot']->update(['planned_start' => '2027-03-02 08:00:00']);
    DB::rollBack();

    expect($this->sent)->toHaveCount(1);
});

it('sends nothing for a plan that is not confirmed, or a change no user sees', function (Closure $change) {
    $change($this->plan);

    expect($this->sent)->toBe([]);
})->with([
    'cancelled plan' => [function (array $plan) {
        $plan['plan']->update(['status' => OperationalPlanStatus::Cancelled]);
        $plan['pilot']->refresh()->update(['planned_start' => '2027-03-02 07:00:00']);
    }],
    'same values' => [fn (array $plan) => $plan['pilot']->update(['planned_start' => '2027-03-02 06:00:00'])],
]);
