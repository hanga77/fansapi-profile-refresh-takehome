<?php

use Illuminate\Support\Str;

return [
    'name' => env('HORIZON_NAME'),
    'domain' => env('HORIZON_DOMAIN'),
    'path' => env('HORIZON_PATH', 'horizon'),
    'use' => 'default',
    'prefix' => env('HORIZON_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'),
    'middleware' => ['web'],

    // Alert in Horizon when the refresh queue waits longer than 60 seconds.
    'waits' => [
        'redis:refresh' => 60,
    ],

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    'silenced' => [],
    'silenced_tags' => [],

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    'fast_termination' => false,
    'memory_limit' => 64,

    'defaults' => [
        'refresh-supervisor' => [
            'connection' => 'redis',
            'queue' => ['refresh'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 4,
            'maxTime' => 3600,      // recycle workers hourly (memory hygiene)
            'maxJobs' => 1000,
            'memory' => 128,
            'tries' => 0,           // jobs define their own retry rules
            // Supervisor kill timeout. Must be > job timeout (30s) and
            // < REDIS_QUEUE_RETRY_AFTER (90s). See README.
            'timeout' => 60,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'refresh-supervisor' => [
                'maxProcesses' => 20,
                'balanceMaxShift' => 2,
                'balanceCooldown' => 3,
            ],
        ],

        'local' => [
            'refresh-supervisor' => [
                'maxProcesses' => 4,
            ],
        ],
    ],
];
