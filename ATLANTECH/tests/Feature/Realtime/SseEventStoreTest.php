<?php

use App\Modules\Realtime\Enums\SseEventType;
use App\Modules\Realtime\Sse\SseEvent;
use App\Modules\Realtime\Sse\SseEventStore;
use App\Modules\Realtime\Sse\SsePublisher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/*
 * P3-I4 step 3: the one-hour events store (CT-05 §3, DEC-05, DEC-11) on a real Redis (`REDIS_DB=14` in phpunit.xml), and the
 * publisher that never fails a committed write (Q9).
 */

beforeEach(function () {
    Redis::connection()->del(config('realtime.stream_key'));
    $this->store = app(SseEventStore::class);
});

function statusEvent(int $requestId, string $status = 'PRELIMINARY_APPROVED', int $terminalId = 3): SseEvent
{
    return SseEvent::forType(SseEventType::RequestStatusChanged, 'berthing_request', $requestId, ['status' => $status], $terminalId);
}

it('stores the event name, the data line and the audience under a stream id', function () {
    $id = $this->store->append(statusEvent(1548));

    [$entry] = $this->store->wait('0-0', 10);

    expect($id)->toMatch('/^\d+-\d+$/')
        ->and($entry->id)->toBe($id)
        ->and($entry->event)->toBe('REQUEST_STATUS_CHANGED')
        ->and(json_decode($entry->data, true))->toMatchArray(['entity' => 'berthing_request', 'id' => 1548, 'status' => 'PRELIMINARY_APPROVED'])
        ->and($entry->audience->terminalId)->toBe(3)
        ->and($entry->toSse())->toStartWith("id: {$id}\nevent: REQUEST_STATUS_CHANGED\ndata: {")
        ->and($this->store->lastId())->toBe($id);
});

it('replays the events after a known id, in order, and nothing for the newest', function () {
    $first = $this->store->append(statusEvent(1));
    $second = $this->store->append(statusEvent(2));
    $third = $this->store->append(statusEvent(3));

    expect(array_map(fn ($entry) => $entry->id, $this->store->replayAfter($first)))->toBe([$second, $third])
        ->and($this->store->replayAfter($third))->toBe([]);
});

it('asks for RESYNC when the id cannot be replayed', function (string $lastEventId) {
    $this->store->append(statusEvent(1));

    expect($this->store->replayAfter($lastEventId))->toBeNull();
})->with([
    'malformed' => ['abc'],
    'older than the oldest kept event' => ['1-0'],
    'unknown inside the range' => ['9999999999999-7'],
]);

it('asks for RESYNC when the stream is gone (lost with Redis)', function () {
    $id = $this->store->append(statusEvent(1));
    Redis::connection()->del(config('realtime.stream_key'));

    expect($this->store->replayAfter($id))->toBeNull()
        ->and($this->store->lastId())->toBe('0-0');
});

it('sends RESYNC for an id older than the retention', function () {
    config(['realtime.retention_seconds' => 1]);
    $old = $this->store->append(statusEvent(1));
    usleep(1_100_000);
    $this->store->append(statusEvent(2));

    expect($this->store->replayAfter($old))->toBeNull();
});

it('waits for a new event and returns nothing when none comes', function () {
    $cursor = $this->store->lastId();

    expect($this->store->wait($cursor, 50))->toBe([]);
});

it('logs a warning and returns null when Redis fails, so the committed write still succeeds', function () {
    Log::spy();
    config(['realtime.redis_connection' => 'missing-connection']);

    expect(app(SsePublisher::class)->publish(statusEvent(1548)))->toBeNull();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'SSE event not stored'
        && $context['event'] === 'REQUEST_STATUS_CHANGED' && $context['id'] === 1548);
});
