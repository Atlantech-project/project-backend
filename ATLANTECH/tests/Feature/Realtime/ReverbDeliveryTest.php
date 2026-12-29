<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\User;
use App\Modules\MasterData\Enums\PortSettingValueType;
use App\Modules\MasterData\Models\PortSetting;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\TabletSocket;

/*
 * P5-N2 done-when, against a real `php artisan reverb:start` process that the test starts itself (so CI needs no service): a
 * tablet receives the updates meant for its user only (CT-06). The one test file that opens real WebSocket connections.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    $this->seed(ReferenceDataSeeder::class);
    PortSetting::query()->updateOrCreate(['setting_key' => 'min_app_version'], ['setting_value' => '1.0.0', 'value_type' => PortSettingValueType::String]);

    $free = stream_socket_server('tcp://127.0.0.1:0');
    $this->port = (int) Str::afterLast(stream_socket_get_name($free, false), ':');
    fclose($free);

    $this->reverb = new Process(
        [PHP_BINARY, 'artisan', 'reverb:start', '--host=127.0.0.1', "--port={$this->port}"],
        base_path(),
        ['REVERB_APP_ID' => 'test-app', 'REVERB_APP_KEY' => 'test-key', 'REVERB_APP_SECRET' => 'test-secret', 'BROADCAST_CONNECTION' => 'reverb'],
    );
    $this->reverb->start();
    TabletSocket::waitForServer($this->port, $this->reverb);

    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
        'broadcasting.connections.reverb.options.port' => $this->port,
    ]);
});

afterEach(function () {
    $this->reverb->stop(1);
    DB::rollBack();
    DB::disconnect();
});

/**
 * Sign in, connect, get the signature from the API and join the user's channel, as the app does.
 */
function connectTablet(User $user, int $port): TabletSocket
{
    $headers = ['X-App-Version' => '1.0.0', 'X-Device-Id' => "tablet-{$user->id}"];
    app('auth')->forgetGuards();
    $token = test()->flushHeaders()->withHeaders($headers)
        ->postJson('/api/v1/auth/mobile/login', ['username' => $user->username, 'password' => 'password', 'platform' => 'ANDROID'])
        ->assertOk()->json('token');

    $tablet = TabletSocket::connect($port, 'test-key');
    $channel = "private-user.{$user->id}";
    app('auth')->forgetGuards();
    $auth = test()->flushHeaders()->withHeaders([...$headers, 'Authorization' => "Bearer {$token}"])
        ->postJson('/api/v1/broadcasting/auth', ['socket_id' => $tablet->socketId, 'channel_name' => $channel])
        ->assertOk()->json('auth');
    $tablet->send('pusher:subscribe', ['channel' => $channel, 'auth' => $auth]);

    expect($tablet->receive()['event'])->toBe('pusher_internal:subscription_succeeded');

    return $tablet;
}

it('delivers a re-assigned task to the tablets of the users it concerns and to nobody else', function () {
    $pilot = makeUserWithRole(Role::MarinePilot);
    $bystander = makeUserWithRole(Role::MarinePilot);
    $component = confirmedPlan($pilot, null)['pilot'];
    $pilotTablet = connectTablet($pilot, $this->port);
    $bystanderTablet = connectTablet($bystander, $this->port);

    $component->update(['planned_start' => '2027-03-02 07:00:00']);

    $message = $pilotTablet->receive();
    expect($message['event'])->toBe('user.event')
        ->and($message['channel'])->toBe("private-user.{$pilot->id}")
        ->and($message['data'])->toHaveKeys(['event_id', 'type', 'entity', 'entity_id'])->toHaveCount(4)
        ->and($message['data'])->toMatchArray(['type' => 'TASK_UPDATED', 'entity' => 'plan_component', 'entity_id' => $component->id]);

    // The answer to a ping is the next thing the other tablet gets, so nothing was sent to it before.
    $bystanderTablet->send('pusher:ping', []);
    expect($bystanderTablet->receive()['event'])->toBe('pusher:pong');
});

it('refuses a signature made for another connection or another channel, and messages from a tablet', function () {
    $pilot = makeUserWithRole(Role::MarinePilot);
    $sign = fn (string $socketId, string $channel): string => 'test-key:'.hash_hmac('sha256', "{$socketId}:{$channel}", 'test-secret');
    $stranger = TabletSocket::connect($this->port, 'test-key');

    $stranger->send('pusher:subscribe', ['channel' => "private-user.{$pilot->id}", 'auth' => $sign('1.1', "private-user.{$pilot->id}")]);
    expect($stranger->receive()['event'])->toBe('pusher:error');

    $stranger->send('pusher:subscribe', ['channel' => "private-user.{$pilot->id}", 'auth' => $sign($stranger->socketId, 'private-user.0')]);
    expect($stranger->receive()['event'])->toBe('pusher:error');

    $tablet = connectTablet($pilot, $this->port);
    $tablet->send('client-hello', [], "private-user.{$pilot->id}");
    expect($tablet->receive())->event->toBe('pusher:error')->data->code->toBe(4301);
});
