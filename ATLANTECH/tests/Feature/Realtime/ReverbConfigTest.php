<?php

/*
 * P5-N2: Reverb accepts connections only when both the key and the secret are set (`config/reverb.php`).
 */

afterEach(function () {
    unset($_ENV['REVERB_APP_KEY'], $_ENV['REVERB_APP_SECRET'], $_SERVER['REVERB_APP_KEY'], $_SERVER['REVERB_APP_SECRET']);
});

it('registers no app unless both the key and the secret are set', function (string $key, string $secret, int $apps) {
    $_ENV['REVERB_APP_KEY'] = $_SERVER['REVERB_APP_KEY'] = $key;
    $_ENV['REVERB_APP_SECRET'] = $_SERVER['REVERB_APP_SECRET'] = $secret;

    expect((require config_path('reverb.php'))['apps']['apps'])->toHaveCount($apps);
})->with([
    'both' => ['test-key', 'test-secret', 1],
    'no secret' => ['test-key', '', 0],
    'no key' => ['', 'test-secret', 0],
]);
