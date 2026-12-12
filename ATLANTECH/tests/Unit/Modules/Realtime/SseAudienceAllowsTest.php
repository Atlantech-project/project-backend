<?php

use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseAudience;
use App\Modules\Realtime\Sse\SseViewer;

/*
 * P3-I4 step 4: who receives a stored event (CT-05 §4). Port-wide roles get every terminal; terminal-scoped roles only their own.
 */

dataset('viewers', [
    'port staff, port-wide' => [new SseViewer(41, 'PORT_STAFF', false, []), true, true],
    'terminal officer of terminal 3' => [new SseViewer(57, 'TERMINAL_OFFICER', true, [3]), true, false],
    'terminal officer of terminal 5' => [new SseViewer(63, 'TERMINAL_OFFICER', true, [5]), false, false],
    'marine safety officer, in no group' => [new SseViewer(70, 'MARINE_SAFETY_OFFICER', false, []), false, false],
    'no active role' => [new SseViewer(71, null, false, []), false, false],
]);

it('sends a terminal event to its receivers of that terminal only', function (SseViewer $viewer, bool $statusChange, bool $baplie) {
    expect(SseAudience::forType(SseEventType::RequestStatusChanged, 3)->allows($viewer))->toBe($statusChange)
        ->and(SseAudience::forType(SseEventType::BaplieParsed, 3)->allows($viewer))->toBe($baplie);
})->with('viewers');

it('sends a port-wide event to every viewer of a receiver role', function () {
    $audience = SseAudience::forType(SseEventType::RequestStatusChanged, null);

    expect($audience->allows(new SseViewer(63, 'TERMINAL_OFFICER', true, [5])))->toBeTrue()
        ->and($audience->allows(new SseViewer(70, 'MARINE_SAFETY_OFFICER', false, [])))->toBeFalse();
});

it('sends a user event to that user only, whatever the role', function () {
    $audience = SseAudience::user(70);

    expect($audience->allows(new SseViewer(70, 'MARINE_SAFETY_OFFICER', false, [])))->toBeTrue()
        ->and($audience->allows(new SseViewer(41, 'PORT_STAFF', false, [])))->toBeFalse();
});
