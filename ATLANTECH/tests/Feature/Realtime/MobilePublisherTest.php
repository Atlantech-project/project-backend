<?php

use App\Modules\Realtime\Mobile\MobileEvent;
use App\Modules\Realtime\Mobile\MobilePublisher;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * P5-N2: the events of CT-06 §2 as they leave the backend, and what happens when Reverb cannot take them.
 */

it('sends ids only, on the user\'s channel, under the one event name', function (MobileEvent $event, string $type, string $entity) {
    $broadcaster = Mockery::mock(Broadcaster::class);
    $broadcaster->shouldReceive('broadcast')->once()->with(['private-user.41'], 'user.event', [
        'event_id' => $event->id, 'type' => $type, 'entity' => $entity, 'entity_id' => 5012,
    ]);
    $this->mock(Factory::class)->shouldReceive('connection')->andReturn($broadcaster);

    expect(app(MobilePublisher::class)->publish($event))->toBeTrue();
})->with([
    'task' => [fn () => MobileEvent::taskUpdated(41, 5012), 'TASK_UPDATED', 'plan_component'],
    'notification' => [fn () => MobileEvent::notificationCreated(41, 5012), 'NOTIFICATION_CREATED', 'notification'],
]);

it('gives every event its own event_id', function () {
    expect(MobileEvent::taskUpdated(41, 5012)->id)->not->toBe(MobileEvent::taskUpdated(41, 5012)->id);
});

it('returns false and logs when nothing listens on the Reverb port, without throwing', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
        'broadcasting.connections.reverb.options.port' => 1,
    ]);
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'Mobile event not sent'
        && $context['user_id'] === 41 && $context['entity_id'] === 5012);

    expect(app(MobilePublisher::class)->publish(MobileEvent::taskUpdated(41, 5012)))->toBeFalse();
});

it('gives up on a Reverb that accepts the connection and never answers', function () {
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
        'broadcasting.connections.reverb.options.port' => (int) Str::afterLast(stream_socket_get_name($silent, false), ':'),
    ]);
    $start = microtime(true);

    expect(app(MobilePublisher::class)->publish(MobileEvent::taskUpdated(41, 5012)))->toBeFalse()
        ->and(microtime(true) - $start)->toBeLessThan(5);

    fclose($silent);
});
