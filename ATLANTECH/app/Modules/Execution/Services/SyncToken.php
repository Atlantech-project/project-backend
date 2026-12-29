<?php

namespace App\Modules\Execution\Services;

use Carbon\CarbonImmutable;

/**
 * The opaque `sync_token` of `GET /sync/changes`: the server time the next call asks from. It is taken a few seconds
 * before the read, so a change committed while the read ran comes again instead of being missed; the app upserts by id.
 */
class SyncToken
{
    private const int OVERLAP_SECONDS = 5;

    private const string PREFIX = 'v1.';

    public static function issue(CarbonImmutable $readStartedAt): string
    {
        return self::PREFIX.rtrim(strtr(base64_encode($readStartedAt->subSeconds(self::OVERLAP_SECONDS)->utc()->format('Y-m-d\TH:i:s\Z')), '+/', '-_'), '=');
    }

    /**
     * The time a token holds, or null when this server cannot read it.
     */
    public static function read(string $token): ?CarbonImmutable
    {
        if (! str_starts_with($token, self::PREFIX)) {
            return null;
        }

        $time = base64_decode(strtr(substr($token, strlen(self::PREFIX)), '-_', '+/'), true);

        if ($time === false || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $time) !== 1) {
            return null;
        }

        return CarbonImmutable::parse($time);
    }
}
