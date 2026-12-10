<?php

declare(strict_types=1);

use Illuminate\Support\Str;

/*
 * Horizon supervisors (ADR-0010, spec 16).
 *
 * Why this file exists at all: Horizon's shipped default supervises the `default` queue only, while
 * RunAnalysisJob dispatches analytics runs to `analytics` (and agent runs to `agents`). Without these
 * supervisors a claimed run is never executed and the ledger expires it with "no result within timeout_s" —
 * a scheduled job that cannot run leaves no trace except an expired row.
 */

return [
    'domain' => env('HORIZON_DOMAIN'),
    'path' => env('HORIZON_PATH', 'horizon'),
    'use' => 'default',

    'prefix' => env('HORIZON_PREFIX', Str::slug((string) env('APP_NAME', 'laravel'), '_') . '_horizon:'),

    'middleware' => ['web'],

    'waits' => [
        'redis:default' => 60,
        'redis:analytics' => 60,
        'redis:agents' => 120,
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

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    'fast_termination' => false,
    'memory_limit' => 64,

    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
        // Deterministic analytics never compete with agents for workers (spec 16).
        'supervisor-analytics' => [
            'connection' => 'redis',
            'queue' => ['analytics'],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 300,
            'nice' => 5,
        ],
        'supervisor-agents' => [
            'connection' => 'redis',
            'queue' => ['agents'],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 300,
            'nice' => 5,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-1' => ['maxProcesses' => 10, 'balanceMaxShift' => 1, 'balanceCooldown' => 3],
            'supervisor-analytics' => ['maxProcesses' => 2],
            'supervisor-agents' => ['maxProcesses' => 1],
        ],
        'local' => [
            'supervisor-1' => ['maxProcesses' => 3],
            'supervisor-analytics' => ['maxProcesses' => 1],
            'supervisor-agents' => ['maxProcesses' => 1],
        ],
    ],
];
