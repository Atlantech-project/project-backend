<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseAudience;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SseViewer;
use Carbon\CarbonImmutable;

/*
 * P3-I4 step 2: the CT-05 event list and receivers (`contracts/realtime-sse.md:41-73`). Realtime keeps roles as SQL
 * strings, so these tests fail when a role string drifts from Access\Enums\Role.
 */

it('has every CT-05 event and nothing else', function () {
    $names = array_map(fn (SseEventType $type): string => $type->value, SseEventType::cases());

    expect($names)->toEqualCanonicalizing([
        'REQUEST_STATUS_CHANGED', 'BAPLIE_PARSED', 'ENTRY_WINDOW_READY', 'RECOMMENDATION_READY', 'PLAN_CONFIRMED',
        'PLAN_CANCELLED', 'ASSIGNMENT_CHANGED', 'NOTIFICATION_CREATED', 'NOTIFICATION_ACKNOWLEDGED', 'DEVIATION_DETECTED',
        'REPLAN_PROPOSED', 'YARD_RECOMMENDATION_READY', 'YARD_RECOMMENDATION_FAILED', 'DRIFT_ALERT', 'RUN_FAILED', 'RESYNC',
    ]);
});

it('names only real roles as receivers', function () {
    $roles = array_map(fn (Role $role): string => $role->value, Role::cases());

    foreach (SseEventType::cases() as $type) {
        expect(array_diff($type->receiverRoles() ?? [], $roles))->toBe([], $type->value);
    }
});

it('keeps the CT-05 §4 groups, without the tablet roles', function () {
    expect(SseEventType::OFFICE)->toEqualCanonicalizing([
        Role::PortGm->value, Role::PortStaff->value, Role::PilotageManager->value, Role::PilotageOfficer->value,
        Role::TugManager->value, Role::TugOfficer->value, Role::TerminalAdmin->value, Role::TerminalOfficer->value,
    ])
        ->and(SseEventType::DISPATCH)->toEqualCanonicalizing([
            Role::PortStaff->value, Role::PilotageManager->value, Role::PilotageOfficer->value, Role::TugManager->value,
            Role::TugOfficer->value, Role::TerminalAdmin->value, Role::TerminalOfficer->value,
        ])
        ->and(array_intersect(SseEventType::OFFICE, [Role::MarinePilot->value, Role::TugMaster->value, Role::TerminalSupervisor->value]))
        ->toBe([]);
});

it('gives each event the receivers of CT-05 §5', function (SseEventType $type, ?array $roles) {
    expect($type->receiverRoles())->toBe($roles);
})->with([
    'status change to the office' => [SseEventType::RequestStatusChanged, SseEventType::OFFICE],
    'assignment to dispatch' => [SseEventType::AssignmentChanged, SseEventType::DISPATCH],
    'BAPLIE to port staff' => [SseEventType::BaplieParsed, ['PORT_STAFF']],
    'entry window to port staff' => [SseEventType::EntryWindowReady, ['PORT_STAFF']],
    'run failure to port staff' => [SseEventType::RunFailed, ['PORT_STAFF']],
    'yard result to the terminal officer' => [SseEventType::YardRecommendationReady, ['TERMINAL_OFFICER']],
    'drift to the general manager' => [SseEventType::DriftAlert, ['PORT_GM']],
    'notification to one user' => [SseEventType::NotificationCreated, null],
    'resync to the reconnecting client' => [SseEventType::Resync, null],
]);

it('builds the data line in CT-05 order, with the time in UTC microseconds', function () {
    $event = new SseEvent(
        SseEventType::RecommendationReady,
        'berthing_request',
        1550,
        ['recommendation_id' => 880, 'status' => 'RECOMMENDATION_GENERATED'],
        SseAudience::forType(SseEventType::RecommendationReady, 3),
        CarbonImmutable::parse('2026-11-02 12:02:14.123456', 'Africa/Cairo'),
    );

    expect(json_encode($event->data()))
        ->toBe('{"entity":"berthing_request","id":1550,"recommendation_id":880,"status":"RECOMMENDATION_GENERATED","at":"2026-11-02T10:02:14.123456Z"}');
});

it('addresses notifications to one user and refuses roles for them', function () {
    $event = SseEvent::forUser(SseEventType::NotificationCreated, 'notification', 77, ['type' => 'RECOMMENDATION_READY'], 41);

    expect($event->audience->toArray())->toBe(['roles' => [], 'terminal_id' => null, 'user_id' => 41])
        ->and(fn () => SseAudience::forType(SseEventType::NotificationCreated, null))->toThrow(LogicException::class);
});

it('never publishes RESYNC', function () {
    expect(fn () => new SseEvent(SseEventType::Resync, 'x', 1, [], SseAudience::user(1), CarbonImmutable::now()))
        ->toThrow(LogicException::class);
});

it('round-trips the audience through its stored form', function () {
    $audience = SseAudience::forType(SseEventType::RequestStatusChanged, 3);

    expect(SseAudience::fromArray(json_decode(json_encode($audience->toArray()), true)))->toEqual($audience);
});

it('keeps a stream open only while the role and terminals stay the same', function () {
    $viewer = new SseViewer(57, 'TERMINAL_OFFICER', true, [3]);

    expect($viewer->sameScopeAs(new SseViewer(57, 'TERMINAL_OFFICER', true, [3])))->toBeTrue()
        ->and($viewer->sameScopeAs(new SseViewer(57, 'TERMINAL_OFFICER', true, [5])))->toBeFalse()
        ->and($viewer->sameScopeAs(new SseViewer(57, 'PORT_STAFF', false, [])))->toBeFalse();
});
