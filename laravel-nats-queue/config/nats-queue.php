<?php declare(strict_types=1);

return [
    'driver' => 'nats',
    'host' => env('NATS_HOST', '127.0.0.1'),
    'port' => (int) env('NATS_PORT', 4222),
    'user' => env('NATS_USER') ?: null,
    'pass' => env('NATS_PASS') ?: null,
    'timeout' => (float) env('NATS_TIMEOUT', 1),
    'queue' => env('NATS_QUEUE', 'default'),
    'stream_prefix' => env('NATS_QUEUE_STREAM_PREFIX', 'LARAVEL_JOBS'),
    'subject_prefix' => env('NATS_QUEUE_SUBJECT_PREFIX', 'laravel.jobs'),
    'replicas' => (int) env('NATS_QUEUE_REPLICAS', 1),
    'retry_after' => (int) env('NATS_QUEUE_RETRY_AFTER', 900),
    'after_commit' => true,
];
