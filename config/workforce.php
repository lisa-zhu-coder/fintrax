<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Workforce module settings
    |--------------------------------------------------------------------------
    */
    'device_token_bytes' => 32,
    'activation_code_ttl_minutes' => 60,
    /*
    | Un PIN mal escrito no identifica a quién lo ha tecleado.
    | pin_max_attempts ya no bloquea a un empleado por un fallo anónimo.
    | La fuerza bruta se frena en el terminal: 20 intentos y 30 minutos.
    */
    'pin_max_attempts' => 5,
    'pin_lock_minutes' => 15,
    'device_pin_max_attempts' => 20,
    'device_pin_lock_minutes' => 30,
    'pin_reveal_attempt_limit' => 5,
    'pin_reveal_attempt_decay_seconds' => 900,
    /*
    | Claves propias del PIN, distintas de APP_KEY.
    | En local se generan y se guardan solo en .env.
    | En Laravel Cloud se definen como variables de entorno del proyecto.
    | No uses estas claves de desarrollo como claves de producción.
    | Rotación y recuperación: docs/workforce/pin-cifrado.md
    */
    'pin_crypto' => [
        'version' => (int) env('PIN_KEY_VERSION', 1),
        'cipher_key' => env('PIN_CIPHER_KEY'),
        'lookup_key' => env('PIN_LOOKUP_KEY'),
        'previous_version' => env('PIN_KEY_VERSION_PREVIOUS'),
        'previous_cipher_key' => env('PIN_CIPHER_KEY_PREVIOUS'),
        'previous_lookup_key' => env('PIN_LOOKUP_KEY_PREVIOUS'),
    ],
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
