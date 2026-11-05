<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Workforce module settings
    |--------------------------------------------------------------------------
    */
    'device_token_bytes' => 32,
    'activation_code_ttl_minutes' => 60,
    'pin_max_attempts' => 5,
    'pin_lock_minutes' => 15,
    'device_pin_max_attempts' => 20,
    'device_pin_lock_minutes' => 30,
    'offline_credential_ttl_hours' => 12,
    'sync_max_batch_size' => 100,
    'clock_skew_warning_seconds' => 120,
    'clock_skew_review_seconds' => 900,

    /*
    | Offline PIN verifier (NOT a server secret in the browser).
    | See docs/workforce/offline-pin-security.md — residual risk is accepted
    | only with short-lived bundles, high KDF cost and admin review flags.
    */
    'offline_pin' => [
        'enabled' => false, // do not ship offline PIN verification until approved
        'algo' => 'PBKDF2-SHA256',
        'iterations' => 200_000,
        'bundle_version' => 1,
    ],
];
