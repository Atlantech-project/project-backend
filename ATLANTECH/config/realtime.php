<?php

/*
 * The dashboard's live update stream, `GET /api/v1/events` (P3-I4, CT-05 `contracts/realtime-sse.md`, DEC-05), and the address of the
 * mobile WebSocket (`mobile`, P5-N2, CT-06).
 */
return [

    /*
     * The Redis connection and the stream key that hold the events. The key gets the connection's prefix.
     */
    'redis_connection' => env('SSE_REDIS_CONNECTION', 'default'),

    'stream_key' => env('SSE_STREAM_KEY', 'sse:events'),

    /*
     * How long events are kept for the `Last-Event-ID` catch-up (CT-05 §3: 1 hour). An older id gets `RESYNC`.
     */
    'retention_seconds' => (int) env('SSE_RETENTION_SECONDS', 3600),

    /*
     * A `: ping` comment is sent when nothing else was written for this long (Q3). CT-05 §2 asks for at least every 30 s; 15 s
     * also stays under the 60 s idle timeouts of nginx and common load balancers, and frees the worker of a closed tab sooner.
     */
    'ping_seconds' => (int) env('SSE_PING_SECONDS', 15),

    /*
     * The longest one `XREAD BLOCK` waits. A new event ends the wait at once, so this does not delay delivery (Q3).
     */
    'block_ms' => (int) env('SSE_BLOCK_MS', 5000),

    /*
     * How often an open stream reads the viewer again; it closes when the account is no longer usable, or the role or
     * terminal changed (Q8).
     */
    'recheck_seconds' => (int) env('SSE_RECHECK_SECONDS', 60),

    /*
     * The server closes a stream after this long and the browser reconnects with `Last-Event-ID` (CT-05 §2, Q3).
     */
    'max_connection_seconds' => (int) env('SSE_MAX_CONNECTION_SECONDS', 600),

    /*
     * The `retry:` line: how long the browser waits before it reconnects (CT-05 §2: 3000).
     */
    'retry_ms' => 3000,

    /*
     * How the tablet reaches Reverb, on the same host as the API; `GET /api/v1/system/info` returns it (CT-04). On the port
     * server this is NGINX, not the Reverb process.
     */
    'mobile' => [
        'scheme' => env('REVERB_PUBLIC_SCHEME', 'ws'),
        'port' => (int) env('REVERB_PUBLIC_PORT', 8081),
    ],

];
