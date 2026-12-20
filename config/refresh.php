<?php

return [

    'http' => [
        'base_url' => env('UPSTREAM_BASE_URL', 'http://127.0.0.1:8081'),
        'path' => env('UPSTREAM_PATH', '/_upstream/profiles/{username}'),
        'connect_timeout' => 3,
        'timeout' => 10,
        'max_body_bytes' => 512 * 1024,
    ],

    'job' => [
        'queue' => env('REFRESH_QUEUE', 'refresh'),
        'timeout' => 30,
        'max_upstream_attempts' => 5,
        'retry_until_minutes' => 30,
        'overlap_expire_seconds' => (int) env('REFRESH_OVERLAP_EXPIRE', 120),
    ],

    'backoff' => [
        'base_s' => 2,
        'cap_s' => 120,
    ],

    'rate_limit' => [
        'default_cooldown_s' => 15,
        'max_cooldown_s' => 300,
    ],

    'interval' => [
        'hot_threshold' => 100_000,
        'hot_hours' => 24,
        'cold_hours' => 72,
    ],

    'dispatch' => [
        'per_account_per_tick' => 50,
        'chunk' => 500,
    ],

    'pending_stale_after_minutes' => 45,

    'queue_retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),

    'horizon_timeout' => 60,

    // Short lived state (account cooldown, concurrency slots, fake upstream
    // scenarios). Redis in production, array in tests.
    'state_store' => env('REFRESH_STATE_STORE', 'redis'),

    // Account cooldown, per-account concurrency and fair dispatch. The
    // workload turns this off to reproduce the queue side of the incident.
    'isolation_enabled' => (bool) env('REFRESH_ISOLATION_ENABLED', true),

    'handler' => env('REFRESH_HANDLER', 'fixed'),

    'source' => env('UPSTREAM_SOURCE', 'fake'),

    'writes_enabled' => (bool) env('REFRESH_WRITES_ENABLED', true),

];
