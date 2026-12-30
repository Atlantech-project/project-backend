<?php

use App\Modules\Access\Enums\Role;
use App\Modules\MasterData\Models\Berth;
use App\Modules\MasterData\Models\TugMasterProfile;
use App\Modules\Plan\Services\ResourceAvailability;
use App\Modules\Recommendation\Models\RecommendationOption;
use App\Modules\Shared\Enums\ResourceKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * P4-L1: the availability rules of DEC-32, on 2027-03-10 (Cairo, UTC+2). Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    usePortProfile();
    $this->availability = app(ResourceAvailability::class);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

/**
 * @return array{CarbonImmutable, CarbonImmutable} A job on 2027-03-10, in UTC.
 */
function job(string $from = '10:00', string $to = '12:00'): array
{
    return [CarbonImmutable::parse("2027-03-10 {$from}", 'UTC'), CarbonImmutable::parse("2027-03-10 {$to}", 'UTC')];
}

/**
 * A confirmed plan whose berth, tug and pilot are held from 10:00 to 12:00.
 *
 * @param  array<string, array<string, mixed>>  $changes  Columns by component: `berth`, `pilot`, `tug`.
 * @return array<string, mixed>
 */
function planHolding(array $changes): array
{
    $plan = confirmedPlan(null, null);

    foreach (['berth', 'pilot', 'tug'] as $part) {
        $plan[$part]->update(['planned_start' => '2027-03-10 10:00:00', 'planned_end' => '2027-03-10 12:00:00', ...$changes[$part] ?? []]);
    }

    return $plan;
}

describe('pilot', function () {
    it('is available on a shift that covers the job', function () {
        expect($this->availability->pilotIsAvailable(rosteredPilot()->user_id, ...job()))->toBeTrue();
    });

    it('is not available without a covering shift', function (string $date, string $from, string $to) {
        $pilot = makePilot();
        rosterOn($pilot, $date, $from, $to);

        expect($this->availability->pilotIsAvailable($pilot->user_id, ...job()))->toBeFalse();
    })->with([
        'another day' => ['2027-03-12', '00:01:00', '00:00:00'],
        'ends during the job' => ['2027-03-10', '08:00:00', '13:00:00'],
        'starts during the job' => ['2027-03-10', '13:00:00', '20:00:00'],
    ]);

    it('is not available when the job crosses a shift change, even if the pilot works both shifts', function () {
        $pilot = makePilot();
        rosterOn($pilot, '2027-03-10', '05:00:00', '13:00:00');
        rosterOn($pilot, '2027-03-10', '13:00:00', '21:00:00');

        expect($this->availability->pilotIsAvailable($pilot->user_id, ...job()))->toBeFalse()
            ->and($this->availability->pilotIsAvailable($pilot->user_id, ...job('09:00', '11:00')))->toBeTrue();
    });

    it('counts a night shift that began on the day before', function () {
        $pilot = makePilot();
        rosterOn($pilot, '2027-03-09', '20:00:00', '08:00:00');

        expect($this->availability->pilotIsAvailable($pilot->user_id, ...job('04:00', '06:00')))->toBeTrue()
            ->and($this->availability->pilotIsAvailable($pilot->user_id, ...job('05:00', '06:01')))->toBeFalse();
    });

    it('is not available when deactivated or in another role', function () {
        $deactivated = rosteredPilot();
        $deactivated->user->update(['is_active' => false]);
        $moved = rosteredPilot();
        moveUserToHarbourRole($moved->user, Role::PortStaff);

        expect($this->availability->pilotIsAvailable($deactivated->user_id, ...job()))->toBeFalse()
            ->and($this->availability->pilotIsAvailable($moved->user_id, ...job()))->toBeFalse();
    });

    it('is busy through the option of a confirmed plan until someone is assigned, and then through the assignment', function () {
        [$ofOption, $assigned] = [rosteredPilot(), rosteredPilot()];
        $plan = planHolding(['pilot' => ['assigned_user_id' => null, 'assigned_at' => null]]);
        RecommendationOption::query()->whereKey($plan['plan']->recommendation_option_id)->update(['pilot_user_id' => $ofOption->user_id]);

        expect($this->availability->pilotIsAvailable($ofOption->user_id, ...job()))->toBeFalse()
            ->and($this->availability->pilotIsAvailable($assigned->user_id, ...job()))->toBeTrue();

        $plan['pilot']->update(['assigned_user_id' => $assigned->user_id, 'assigned_at' => now()]);

        expect($this->availability->pilotIsAvailable($ofOption->user_id, ...job()))->toBeTrue()
            ->and($this->availability->pilotIsAvailable($assigned->user_id, ...job()))->toBeFalse();
    });
});

describe('tug', function () {
    it('is available with its tug master on shift, also while it is BUSY now', function (string $status, bool $available) {
        $tug = rosteredTug();
        $tug->update(['status' => $status]);

        expect($this->availability->tugIsAvailable($tug->id, ...job()))->toBe($available);
    })->with([['AVAILABLE', true], ['BUSY', true], ['MAINTENANCE', false], ['INACTIVE', false]]);

    it('is not available without a tug master who can work', function () {
        $noShift = rosteredTug();
        DB::table('tug_master_schedules')->delete();
        $noMaster = rosteredTug();
        TugMasterProfile::query()->where('assigned_tugboat_id', $noMaster->id)->update(['assigned_tugboat_id' => null]);
        $inactiveMaster = rosteredTug();
        TugMasterProfile::query()->where('assigned_tugboat_id', $inactiveMaster->id)->sole()->user->update(['is_active' => false]);

        expect($this->availability->tugIsAvailable($noShift->id, ...job()))->toBeFalse()
            ->and($this->availability->tugIsAvailable($noMaster->id, ...job()))->toBeFalse()
            ->and($this->availability->tugIsAvailable($inactiveMaster->id, ...job()))->toBeFalse();
    });

    it('is busy only while the jobs overlap: back-to-back jobs are fine', function (string $from, string $to, bool $available) {
        $tug = rosteredTug();
        planHolding(['tug' => ['tugboat_id' => $tug->id]]);

        expect($this->availability->tugIsAvailable($tug->id, ...job($from, $to)))->toBe($available);
    })->with([
        'before' => ['08:00', '10:00', true],
        'after' => ['12:00', '14:00', true],
        'overlaps the start' => ['09:00', '10:01', false],
        'overlaps the end' => ['11:59', '13:00', false],
        'inside' => ['10:30', '11:00', false],
        'around' => ['09:00', '13:00', false],
    ]);

    it('is free again when the component is released or the plan is not confirmed any more', function () {
        [$released, $cancelled] = [rosteredTug(), rosteredTug()];
        planHolding(['tug' => ['tugboat_id' => $released->id, 'reservation_state' => 'RELEASED']]);
        planHolding(['tug' => ['tugboat_id' => $cancelled->id]])['plan']->update(['status' => 'CANCELLED']);

        expect($this->availability->tugIsAvailable($released->id, ...job()))->toBeTrue()
            ->and($this->availability->tugIsAvailable($cancelled->id, ...job()))->toBeTrue();
    });

    it('is not available when its tug master has an overlapping job on another tug', function () {
        $tug = rosteredTug();
        $masterId = TugMasterProfile::query()->where('assigned_tugboat_id', $tug->id)->value('user_id');
        planHolding(['tug' => ['assigned_user_id' => $masterId, 'assigned_at' => now()]]);

        expect($this->availability->tugIsAvailable($tug->id, ...job()))->toBeFalse()
            ->and($this->availability->tugIsAvailable($tug->id, ...job('12:00', '13:00')))->toBeTrue();
    });
});

describe('berth', function () {
    it('is available when it is ACTIVE and no confirmed plan holds it', function () {
        $berth = Berth::factory()->create();
        planHolding(['berth' => ['berth_id' => $berth->id]]);

        expect($this->availability->berthIsAvailable($berth->id, ...job()))->toBeFalse()
            ->and($this->availability->berthIsAvailable($berth->id, ...job('12:00', '14:00')))->toBeTrue()
            ->and($this->availability->berthIsAvailable(Berth::factory()->create(['status' => 'MAINTENANCE'])->id, ...job()))->toBeFalse();
    });

    it('is not held by a pending recommendation', function () {
        $option = confirmableOption(recommendedRequest(null));

        expect($this->availability->berthIsAvailable($option->berth_id, ...job()))->toBeTrue();
    });
});

describe('option', function () {
    it('names every unavailable resource at once', function () {
        $version = recommendedRequest(null);
        [$goodTug, $badTug] = [rosteredTug(), rosteredTug()];
        $badTug->update(['status' => 'MAINTENANCE']);
        $option = confirmableOption($version, 1, ['pilot_user_id' => makePilot()->user_id], [$goodTug, $badTug]);
        Berth::query()->whereKey($option->berth_id)->update(['status' => 'INACTIVE']);

        expect($this->availability->unavailableIn($option, $version->berthing_request_id))->toBe([
            ['type' => ResourceKind::Berth, 'id' => $option->berth_id],
            ['type' => ResourceKind::Tug, 'id' => $badTug->id],
            ['type' => ResourceKind::Pilot, 'id' => $option->pilot_user_id],
        ]);
    });

    it('lets option 2 give way to option 1 of another request, but not to its options 2 and 3 or to its own version', function (string $status, bool $holds) {
        [$tug, $pilot] = [rosteredTug(), rosteredPilot()];
        $other = recommendedRequest(null);
        confirmableOption($other, 1, ['pilot_user_id' => $pilot->user_id], [$tug]);
        $other->forceFill(['status' => $status])->save();

        $version = recommendedRequest(null);
        $first = confirmableOption($version, 1, ['pilot_user_id' => $pilot->user_id], [$tug]);
        $second = confirmableOption($version, 2, ['pilot_user_id' => $pilot->user_id], [$tug]);

        expect($this->availability->unavailableIn($first, $version->berthing_request_id))->toBe([])
            ->and($this->availability->unavailableIn($second, $version->berthing_request_id))->toBe($holds
                ? [['type' => ResourceKind::Tug, 'id' => $tug->id], ['type' => ResourceKind::Pilot, 'id' => $pilot->user_id]]
                : []);
    })->with([['PENDING_REVIEW', true], ['MODIFIED_BY_STAFF', true], ['REPLACED', false], ['INVALIDATED', false], ['REJECTED', false]]);

    it('ignores option 2 of another request', function () {
        $tug = rosteredTug();
        confirmableOption(recommendedRequest(null), 2, [], [$tug]);
        $version = recommendedRequest(null);

        expect($this->availability->unavailableIn(confirmableOption($version, 2, [], [$tug]), $version->berthing_request_id))->toBe([]);
    });

    it('uses the whole berth stay when the solver gave no job interval', function () {
        $pilot = makePilot();
        rosterOn($pilot, '2027-03-10', '08:00:00', '14:00:00');
        $version = recommendedRequest(null);
        $option = confirmableOption($version, 1, ['pilot_user_id' => $pilot->user_id, 'pilot_start' => null, 'pilot_end' => null]);

        expect($this->availability->unavailableIn($option, $version->berthing_request_id))->toBe([['type' => ResourceKind::Pilot, 'id' => $pilot->user_id]]);
    });
});
