<?php

return [
    'header' => 'Idempotency-Key',
    'methods' => ['POST', 'PATCH'],
    'ttl' => 86400,
    'pending_ttl' => 30,

    'storage' => [
        'driver' => 'database',
        'database' => [
            'connection' => null,
            'table' => 'idempotency_records',
        ],
        'cache' => [
            'store' => null,
            'prefix' => 'idempotency',
        ],
    ],

    'on_in_progress' => 'reject',
    'replay_when' => null,
    'wait' => [
        'timeout' => 5,
        'poll_interval_ms' => 150,
    ],

    'key' => [
        'max_length' => 255,
    ],

    'response' => [
        'max_body_size' => 1024 * 1024,
        'encrypt' => false,
        'strip_headers' => ['Set-Cookie'],
        'replayed_header' => 'Idempotency-Replayed',
        'echo_key' => true,
    ],

    'resolvers' => [
        'key' => null,
        'fingerprint' => null,
        'scope' => null,
    ],
];
