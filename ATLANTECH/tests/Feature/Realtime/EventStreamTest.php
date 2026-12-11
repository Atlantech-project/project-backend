<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Models\User;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\Realtime\Contracts\SseViewerResolver;
use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SseEventStore;
use App\Modules\Realtime\Sse\SseViewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
 * P3-I4: `GET /api/v1/events` (CT-05). Refusals before the stream opens, then replay or RESYNC, the role and terminal
 * filter, live delivery, ping, the time limit and the 60 s re-check (Q3, Q8). Streams run with short limits so each test
 * ends by itself.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    config(['realtime.max_connection_seconds' => 0, 'realtime.block_ms' => 50]);

    Redis::connection()->del(config('realtime.stream_key'));
    $this->store = app(SseEventStore::class);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function terminalUser(Role $role, Terminal $terminal): User
{
    return makeUserWithRole($role, [], OrganizationUnit::factory()->create(['terminal_id' => $terminal->id]));
}

function statusChange(int $requestId, int $terminalId): SseEvent
{
    return SseEvent::forType(SseEventType::RequestStatusChanged, 'berthing_request', $requestId, ['status' => 'PRELIMINARY_APPROVED'], $terminalId);
}

function stream(User $user, ?string $lastEventId = null): string
{
    $headers = $lastEventId === null ? [] : ['Last-Event-ID' => $lastEventId];

    return test()->actingAs($user, 'web')->withHeaders($headers)->get('/api/v1/events')->assertOk()->streamedContent();
}

it('opens a no-cache, unbuffered event stream that starts with retry: 3000', function () {
    $response = $this->actingAs(makeUserWithRole(Role::PortStaff), 'web')->get('/api/v1/events');

    $response->assertOk()
        ->assertHeader('Cache-Control', 'no-cache, private')
        ->assertHeader('X-Accel-Buffering', 'no');

    expect($response->headers->get('Content-Type'))->toStartWith('text/event-stream')
        ->and($response->streamedContent())->toStartWith("retry: 3000\n\n");
});

it('refuses a guest with 401 before the stream opens', function () {
    $this->getJson('/api/v1/events')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('refuses the field roles, which use the tablet (CT-06), with 403 FORBIDDEN', function (Role $role) {
    $this->actingAs(makeUserWithRole($role), 'web')->getJson('/api/v1/events')
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
})->with([Role::MarinePilot, Role::TugMaster, Role::TerminalSupervisor]);

it('refuses a deactivated account and a pending password change', function (array $attributes, string $code) {
    $this->actingAs(makeUserWithRole(Role::PortStaff, $attributes), 'web')->getJson('/api/v1/events')
        ->assertForbidden()
        ->assertJsonPath('code', $code);
})->with([
    'deactivated' => [['is_active' => false], 'ACCOUNT_DISABLED'],
    'password change' => [['must_change_password' => true], 'PASSWORD_CHANGE_REQUIRED'],
]);

it('replays the missed events in order, only those of the viewer\'s terminal', function () {
    $three = Terminal::factory()->create();
    $five = Terminal::factory()->create();
    $start = $this->store->append(statusChange(1, $three->id));
    $mine = $this->store->append(statusChange(1548, $three->id));
    $this->store->append(statusChange(1600, $five->id));
    $alsoMine = $this->store->append(statusChange(1549, $three->id));

    $content = stream(terminalUser(Role::TerminalOfficer, $three), $start);

    expect($content)->toContain("id: {$mine}\nevent: REQUEST_STATUS_CHANGED\n")
        ->and($content)->toContain("id: {$alsoMine}\n")
        ->and($content)->not->toContain('"id":1600')
        ->and(strpos($content, $mine))->toBeLessThan(strpos($content, $alsoMine));
});

it('gives a port-wide role the events of every terminal', function () {
    $start = $this->store->append(statusChange(1, Terminal::factory()->create()->id));
    $this->store->append(statusChange(1600, Terminal::factory()->create()->id));

    expect(stream(makeUserWithRole(Role::PortStaff), $start))->toContain('"id":1600');
});

it('keeps an event from a role outside its receivers', function () {
    $start = $this->store->append(statusChange(1, Terminal::factory()->create()->id));
    $this->store->append(SseEvent::forType(SseEventType::BaplieParsed, 'baplie_file', 9, ['berthing_request_id' => 1, 'outcome' => 'PARSED'], null));

    expect(stream(makeUserWithRole(Role::TugOfficer), $start))->not->toContain('BAPLIE_PARSED')
        ->and(stream(makeUserWithRole(Role::PortStaff), $start))->toContain('BAPLIE_PARSED');
});

it('sends one RESYNC, with the newest id, when the id cannot be replayed', function () {
    $newest = $this->store->append(statusChange(1, Terminal::factory()->create()->id));

    $content = stream(makeUserWithRole(Role::PortStaff), '1-0');

    expect(substr_count($content, 'event: RESYNC'))->toBe(1)
        ->and($content)->toContain("id: {$newest}\nevent: RESYNC\ndata: {\"at\":\"")
        ->and($content)->not->toContain('REQUEST_STATUS_CHANGED');
});

it('starts at the newest event when there is no Last-Event-ID', function () {
    $this->store->append(statusChange(1, Terminal::factory()->create()->id));

    expect(stream(makeUserWithRole(Role::PortStaff)))->toBe("retry: 3000\n\n");
});

it('delivers a new event while the stream is open', function () {
    config(['realtime.max_connection_seconds' => 1]);
    $terminalId = Terminal::factory()->create()->id;
    app()->instance(SseEventStore::class, new class(app('redis'), $terminalId) extends SseEventStore
    {
        private bool $sent = false;

        public function __construct($redis, private readonly int $terminalId)
        {
            parent::__construct($redis);
        }

        public function wait(string $cursor, int $blockMs, int $count = 100): array
        {
            if (! $this->sent) {
                $this->sent = true;
                $this->append(statusChange(1548, $this->terminalId));
            }

            return parent::wait($cursor, $blockMs, $count);
        }
    });

    expect(stream(makeUserWithRole(Role::PortStaff)))->toContain('"id":1548');
});

it('pings when idle and ends at the time limit', function () {
    config(['realtime.max_connection_seconds' => 1, 'realtime.ping_seconds' => 0]);
    $started = microtime(true);

    $content = stream(makeUserWithRole(Role::PortStaff));

    expect($content)->toContain(": ping\n\n")
        ->and(microtime(true) - $started)->toBeLessThan(3);
});

it('closes the stream at the re-check when the viewer\'s scope changed', function () {
    config(['realtime.max_connection_seconds' => 30, 'realtime.recheck_seconds' => 0]);
    $user = makeUserWithRole(Role::PortStaff);
    app()->instance(SseViewerResolver::class, new class($user->id) implements SseViewerResolver
    {
        private int $calls = 0;

        public function __construct(private readonly int $userId) {}

        public function resolve(int $userId): ?SseViewer
        {
            return ++$this->calls === 1 ? new SseViewer($this->userId, 'PORT_STAFF', false, []) : null;
        }
    });
    $started = microtime(true);

    stream($user);

    expect(microtime(true) - $started)->toBeLessThan(5);
});

it('reads a role change and a deactivation through the Access resolver', function () {
    $user = makeUserWithRole(Role::PortStaff);
    $resolver = app(SseViewerResolver::class);
    $before = $resolver->resolve($user->id);

    $user->forceFill(['is_active' => false])->save();

    expect($before?->role)->toBe('PORT_STAFF')
        ->and($before?->terminalScoped)->toBeFalse()
        ->and($resolver->resolve($user->id))->toBeNull();
});
