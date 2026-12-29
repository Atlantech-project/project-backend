<?php

/*
 * Broadcasting to the mobile app through Reverb (P5-N2, CT-06 `contracts/realtime-mobile.md`). The dashboard does not use this:
 * it reads the SSE stream (DEC-05, `config/realtime.php`).
 */
return [

    /*
     * `reverb` on the port server; `log` in daily development without a Reverb process; `null` in tests. With anything but
     * `reverb`, `system/info` tells the tablet there are no live updates.
     */
    'default' => env('BROADCAST_CONNECTION', 'null'),

    'connections' => [

        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            // Where Laravel sends the events. The tablet uses another address: `realtime.mobile`.
            'options' => [
                'host' => env('REVERB_HOST', '127.0.0.1'),
                'port' => (int) env('REVERB_PORT', 8081),
                'scheme' => env('REVERB_SCHEME', 'http'),
                'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
                // An event is sent inside the user's request, after the commit, so a Reverb that does not answer may hold it
                // for 2 seconds at most. The Pusher library reads the limit here (its own is 30) and ignores
                // `client_options.timeout`.
                'timeout' => 2,
            ],
            'client_options' => [
                'connect_timeout' => 1,
            ],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
