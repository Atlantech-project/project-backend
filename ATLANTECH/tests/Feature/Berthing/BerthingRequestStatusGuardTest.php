<?php

use App\Modules\Berthing\Enums\BerthingRequestStatus as S;
use App\Modules\Berthing\Models\BerthingRequest;
use Illuminate\Support\Facades\DB;

/*
 * P3-G2 Q2 (DEC-02): the status of a stored berthing request changes only through BerthingRequestTransitions. Inserting a
 * request with its first status, and factories, are not affected. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

it('ignores status in a mass update, and keeps the other fields', function () {
    $request = BerthingRequest::factory()->create(['status' => S::Submitted]);

    $request->update(['status' => S::Completed, 'arrival_draft' => 7.5]);

    expect($request->refresh()->status)->toBe(S::Submitted)
        ->and((float) $request->arrival_draft)->toBe(7.5);
});

it('throws when the status of a stored request is set directly, and stores nothing', function () {
    $request = BerthingRequest::factory()->create(['status' => S::Submitted]);

    expect(fn () => $request->forceFill(['status' => S::Completed])->save())
        ->toThrow(LogicException::class, 'only through BerthingRequestTransitions');

    expect($request->refresh()->status)->toBe(S::Submitted);
});

it('allows the change inside changingStatus only, and closes it again afterwards, also after an error', function () {
    $request = BerthingRequest::factory()->create(['status' => S::Submitted]);

    BerthingRequest::changingStatus(fn () => $request->forceFill(['status' => S::Rejected])->save());

    expect(fn () => BerthingRequest::changingStatus(fn () => throw new RuntimeException('stop')))->toThrow(RuntimeException::class);
    expect(fn () => $request->forceFill(['status' => S::Cancelled])->save())->toThrow(LogicException::class);

    expect($request->refresh()->status)->toBe(S::Rejected);
});

it('lets factories insert a request in any status', function (S $status) {
    expect(BerthingRequest::factory()->create(['status' => $status])->refresh()->status)->toBe($status);
})->with(S::cases());
