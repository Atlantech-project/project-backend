<?php

/*
 * The Reverb server process, `php artisan reverb:start` (P5-N2). One process holds the connections of all tablets.
 */
return [

    'default' => 'reverb',

    'servers' => [

        'reverb' => [
            // Where the process listens. 8081, because phpMyAdmin has 8080 in docker-compose.yml.
            'host' => env('REVERB_SERVER_HOST', '127.0.0.1'),
            'port' => (int) env('REVERB_SERVER_PORT', 8081),
            'path' => '',
            'hostname' => null,
            'options' => [
                'tls' => [],
            ],
            'max_request_size' => 10_000,
            // One server per port, so events do not go through Redis.
            'scaling' => [
                'enabled' => false,
            ],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],

    ],

    'apps' => [

        'provider' => 'config',

        // No app without both the key and the secret, so Reverb then refuses every connection: with an empty secret anyone could
        // compute a valid channel signature.
        'apps' => blank(env('REVERB_APP_KEY')) || blank(env('REVERB_APP_SECRET')) ? [] : [
            [
                'key' => env('REVERB_APP_KEY'),
                'secret' => env('REVERB_APP_SECRET'),
                'app_id' => env('REVERB_APP_ID'),
                'options' => [
                    'host' => env('REVERB_HOST', '127.0.0.1'),
                    'port' => (int) env('REVERB_PORT', 8081),
                    'scheme' => env('REVERB_SCHEME', 'http'),
                    'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
                ],
                // The app is native and sends no browser origin; the channel signature is the access check.
                'allowed_origins' => ['*'],
                'ping_interval' => 60,
                'activity_timeout' => 30,
                'max_connections' => null,
                'max_message_size' => 10_000,
                // A tablet needs one channel, its user's.
                'max_channels_per_connection' => 5,
                // The channel is one way: a tablet may not send messages to the user's other devices.
                'accept_client_events_from' => 'none',
            ],
        ],

    ],

];
