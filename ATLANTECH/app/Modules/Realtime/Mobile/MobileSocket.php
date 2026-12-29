<?php

namespace App\Modules\Realtime\Mobile;

/**
 * The mobile WebSocket as CT-06 names it: the channel of a user, the event name, and the address the app connects to.
 */
class MobileSocket
{
    /**
     * The one Pusher event name; the kind of change is `type` in the data (CT-06 §2).
     */
    public const string EVENT_NAME = 'user.event';

    public static function channelOf(int $userId): string
    {
        return "private-user.{$userId}";
    }

    /**
     * What `GET /system/info` returns as `realtime` (CT-04), or null when this server has no live updates: broadcasting does
     * not go to Reverb, or its key or secret is missing. The app adds the API's own host.
     *
     * @return array{key: string, scheme: string, port: int}|null
     */
    public function address(): ?array
    {
        $reverb = config('broadcasting.connections.reverb');

        if (config('broadcasting.default') !== 'reverb' || blank($reverb['key']) || blank($reverb['secret']) || blank($reverb['app_id'])) {
            return null;
        }

        return [
            'key' => $reverb['key'],
            'scheme' => config('realtime.mobile.scheme'),
            'port' => config('realtime.mobile.port'),
        ];
    }
}
