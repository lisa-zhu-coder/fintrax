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
    | During pilot, every offline event is marked pending_review after server
    | state-machine acceptance. Post-pilot may set this to false so clean
    | offline events become accepted automatically.
    | See docs/workforce/offline-architecture-review.md
    */
    'offline_events_require_review' => true,

    /*
    | Offline PIN verifier (NOT a server secret in the browser).
    | Residual risk of 4-digit PIN + extractable IndexedDB is documented.
    | Browser attempt limits are NOT protection against extracted verifiers.
    | Keep disabled until security evaluation + explicit production approval.
    */
    'offline_pin' => [
        'enabled' => false,
        'algo' => 'PBKDF2-SHA256',
        'iterations' => 200_000,
        'bundle_version' => 1,
        'max_attempts' => 5,
        'lock_minutes' => 15,
    ],
];
