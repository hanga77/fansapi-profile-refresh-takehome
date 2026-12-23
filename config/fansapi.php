<?php

return [
    // "fixed" (default) or "legacy" to reproduce the original incident.
    'handler' => env('FANSAPI_HANDLER', 'fixed'),

    'upstream' => [
        // "http" calls a real base URL, "fake" uses the scripted local upstream.
        'driver' => env('FANSAPI_UPSTREAM_DRIVER', 'fake'),
        'base_url' => env('FANSAPI_UPSTREAM_URL', 'http://127.0.0.1:9999/profiles'),
        // Sent as a header, never logged.
        'token' => env('FANSAPI_UPSTREAM_TOKEN'),
        'connect_timeout' => (int) env('FANSAPI_UPSTREAM_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('FANSAPI_UPSTREAM_TIMEOUT', 10),
        // Fake upstream latency per call, to make queue pressure visible locally.
        'fake_latency_ms' => (int) env('FANSAPI_FAKE_LATENCY_MS', 50),
    ],

    'refresh' => [
        // Strictly more than this many likes => 24h. Exactly 100,000 => 72h.
        'popular_threshold' => 100_000,
        'popular_hours' => 24,
        'default_hours' => 72,
        // After a run gives up, try again this much later (old data is kept).
        'failure_retry_minutes' => 60,
        // A pending marker older than this is treated as lost and re-scheduled.
        'pending_stale_minutes' => 120,
    ],

    'isolation' => [
        // Max refresh jobs talking to the upstream at once for one account.
        'per_account_concurrency' => (int) env('FANSAPI_PER_ACCOUNT_CONCURRENCY', 2),
    ],

    'job' => [
        // Must stay below the Horizon supervisor timeout and below
        // REDIS_QUEUE_RETRY_AFTER. See README "Timeouts".
        'timeout' => 30,
        // A refresh run is abandoned after this many hours of retries.
        'retry_until_hours' => 6,
    ],
];
