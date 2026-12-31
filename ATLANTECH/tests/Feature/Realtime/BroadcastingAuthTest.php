<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\PersonalAccessToken;
use App\Modules\Access\Models\User;
use App\Modules\Access\Models\UserDevice;
use App\Modules\Access\Services\DeviceRevocationService;
use App\Modules\MasterData\Enums\PortSettingValueType;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * P5-N2: POST /api/v1/broadcasting/auth (CT-06 §1). A tablet gets a signature for its own user's channel only. No Reverb
 * process is needed: signing is local. MySQL schema database; every test is rolled back.
 */

const SOCKET_DEVICE_ID = 'tablet-n2';

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    PortSetting::factory()->create(['setting_key' => 'min_app_version', 'setting_value' => '1.2.0', 'value_type' => PortSettingValueType::String]);
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    $this->pilot = makeUserWithRole(Role::MarinePilot);
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function socketToken(User $user): string
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders(['X-App-Version' => '1.2.0', 'X-Device-Id' => SOCKET_DEVICE_ID])
        ->postJson('/api/v1/auth/mobile/login', ['username' => $user->username, 'password' => 'password', 'platform' => 'ANDROID'])
        ->assertOk()
        ->json('token');
}

/**
 * @param  array<string, mixed>  $body  Changes to a valid body for `$user`; null removes a field.
 * @param  array<string, string|null>  $headers  Null removes a default header.
 */
function authorizeChannel(User $user, ?string $token, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $present = fn ($value): bool => $value !== null;

    return test()->flushHeaders()
        ->withHeaders(array_filter(['Authorization' => $token === null ? null : "Bearer {$token}", 'X-App-Version' => '1.2.0', 'X-Device-Id' => SOCKET_DEVICE_ID, ...$headers], $present))
        ->postJson('/api/v1/broadcasting/auth', array_filter(['socket_id' => '1234.5678', 'channel_name' => "private-user.{$user->id}", ...$body], $present));
}

it('signs the caller\'s own channel for the connection, as Reverb checks it', function (Role $role) {
    $user = makeUserWithRole($role);

    authorizeChannel($user, socketToken($user))
        ->assertOk()
        ->assertExactJson(['auth' => 'test-key:'.hash_hmac('sha256', "1234.5678:private-user.{$user->id}", 'test-secret')]);
})->with([Role::MarinePilot, Role::TugMaster, Role::TerminalSupervisor]);

it('refuses another user\'s channel with 403 and audits it', function () {
    $other = makeUserWithRole(Role::MarinePilot);

    authorizeChannel($this->pilot, socketToken($this->pilot), ['channel_name' => "private-user.{$other->id}"])
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonMissingPath('auth');

    $row = AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->sole();
    expect($row->actor_id)->toBe($this->pilot->id)
        ->and($row->after_state['reason'])->toBe('channel_not_own');
});

it('refuses every other channel name with 403', function (Closure $channel) {
    authorizeChannel($this->pilot, socketToken($this->pilot), ['channel_name' => $channel($this->pilot->id)])->assertForbidden();
})->with([
    'public' => [fn (int $id) => "user.{$id}"],
    'presence' => [fn (int $id) => "presence-user.{$id}"],
    'encrypted' => [fn (int $id) => "private-encrypted-user.{$id}"],
    'leading zero' => [fn (int $id) => "private-user.0{$id}"],
    'longer name' => [fn (int $id) => "private-user.{$id}.tasks"],
    'other prefix' => [fn (int $id) => "private-terminal.{$id}"],
]);

it('refuses an office role, which has no field tasks, with 403', function () {
    $staff = makeUserWithRole(Role::PortStaff);

    authorizeChannel($staff, socketToken($staff))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('answers 401 without a token and with an ended one', function (Closure $end) {
    $token = socketToken($this->pilot);
    $end();

    authorizeChannel($this->pilot, $token)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
})->with([
    'expired' => [fn () => PersonalAccessToken::query()->sole()->forceFill(['expires_at' => now()->subMinute()])->save()],
    'signed out' => [fn () => PersonalAccessToken::query()->sole()->revoke()],
    'device revoked' => [fn () => app(DeviceRevocationService::class)->revoke(UserDevice::query()->sole(), makeUserWithRole(Role::PortGm)->id)],
]);

it('answers 401 to a guest', function () {
    authorizeChannel($this->pilot, null)->assertUnauthorized();
});

it('answers 401 to another device than the token\'s', function () {
    authorizeChannel($this->pilot, socketToken($this->pilot), headers: ['X-Device-Id' => 'another-tablet'])->assertUnauthorized();
});

it('refuses a disabled account and a pending password change with 403', function (array $change, string $code) {
    $token = socketToken($this->pilot);
    $this->pilot->forceFill($change)->save();

    authorizeChannel($this->pilot, $token)->assertForbidden()->assertJsonPath('code', $code);
})->with([
    'disabled' => [['is_active' => false], 'ACCOUNT_DISABLED'],
    'password change' => [['must_change_password' => true], 'PASSWORD_CHANGE_REQUIRED'],
]);

it('answers 422 for a missing or malformed field', function (string $field, mixed $value) {
    authorizeChannel($this->pilot, socketToken($this->pilot), [$field => $value])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['errors' => [$field]]);
})->with([
    'no socket_id' => ['socket_id', null],
    'socket_id not two numbers' => ['socket_id', 'abc'],
    'socket_id with a line end' => ['socket_id', "1234.5678\nx"],
    'socket_id a list' => ['socket_id', ['1234.5678']],
    'no channel_name' => ['channel_name', null],
    'channel_name a list' => ['channel_name', ['private-user.1']],
]);

it('answers 426 to an app below the minimum version', function () {
    authorizeChannel($this->pilot, socketToken($this->pilot), headers: ['X-App-Version' => '1.1.0'])
        ->assertStatus(426)
        ->assertJsonPath('code', 'APP_UPDATE_REQUIRED');
});

it('answers 503, never a 200 without a signature, when this server has no live updates', function (array $config) {
    $token = socketToken($this->pilot);
    config($config);

    authorizeChannel($this->pilot, $token)->assertStatus(503)->assertJsonPath('code', 'SERVICE_UNAVAILABLE');
})->with([
    'log driver' => [['broadcasting.default' => 'log']],
    'no key' => [['broadcasting.connections.reverb.key' => null]],
    'no secret' => [['broadcasting.connections.reverb.secret' => '']],
]);

it('signs each connection anew, even when a client sends the same Idempotency-Key', function () {
    $token = socketToken($this->pilot);
    $key = ['Idempotency-Key' => (string) Str::uuid()];

    $first = authorizeChannel($this->pilot, $token, ['socket_id' => '1.1'], $key)->assertOk();
    $second = authorizeChannel($this->pilot, $token, ['socket_id' => '2.2'], $key)->assertOk()->assertHeaderMissing('Idempotent-Replayed');

    expect($second->json('auth'))->not->toBe($first->json('auth'));
});

it('does not answer GET', function () {
    $this->actingAs($this->pilot, 'web')->getJson('/api/v1/broadcasting/auth')->assertStatus(405);
});
