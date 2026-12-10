<?php

namespace App\Modules\Realtime\Contracts;

use App\Modules\Realtime\Sse\SseViewer;

/**
 * Reads who a stream is for. `Realtime` may not use `Access`, so `Access` binds the implementation (P3-I4 step 5).
 */
interface SseViewerResolver
{
    /**
     * The viewer, or null when the user may no longer stream: unknown, deactivated, must change the password, or without
     * an active role that holds `events.read`.
     */
    public function resolve(int $userId): ?SseViewer;
}
