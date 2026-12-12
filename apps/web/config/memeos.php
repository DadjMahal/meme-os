<?php

declare(strict_types=1);


return [
    /*
     | Live execution is NOT part of the MVP (spec 1.3, 19.1). This flag is deliberately a literal,
     | not env(): turning it on must be a reviewed code change + security review (ADR-0008).
     */
    'live_execution' => [
        'enabled' => false,
    ],

    /*
     | Absolute path of the repository's /contracts directory (UI registry, analytics catalog, fixtures).
     | In docker it is mounted read-only at /contracts; outside docker it is ../../contracts from apps/web.
     */
    // S-030: the directory that holds `local/datasets` snapshots (mounted from the repository's data/).
    'dataset_root' => env('MEMEOS_DATASET_ROOT'),

    'contracts_path' => env('MEMEOS_CONTRACTS_PATH', dirname(__DIR__, 3) . '/contracts'),

    /*
     | Sprint 04 (W-201, ADR-0029): one-click demo login. It is a local convenience: the route is
     | registered only when this is true AND the environment is local/testing. Off by default, so a
     | deployment that forgets the placeholder still has no demo door.
     */
    'demo_login' => (bool) env('MEMEOS_DEMO_LOGIN', false),

    /*
     | Task W-033: a run with no terminal event is closed as failed after this many seconds
     | (from the row's own created_at). The bus is the fast path; this is the safety net.
     */
    'simulation_deadline_s' => (int) env('MEMEOS_SIM_DEADLINE_S', 900),

    // R-041: the file the ingestor watches for pause/start (shared volume with the feed container).
    'ingestor_control_path' => env('MEMEOS_INGESTOR_CONTROL', '/data/ingestor/control.json'),

    'bus' => [
        // log  = write envelopes to the log (default until task W-004 lands)
        // nats = publish to JetStream and wait for the ack
        'transport' => env('MEMEOS_BUS_TRANSPORT', 'log'),
        'nats_url' => env('NATS_URL', 'nats://nats:4222'),
        'producer' => 'web',
        'max_attempts' => 10,
    ],

    'ai' => [
        // Resolves `secret_ref` -> secret value. "env" is for local dev only (ADR-0007).
        'secret_resolver' => env('MEMEOS_SECRET_RESOLVER', 'env'),
    ],

    'analytics' => [
        // The every-minute planner pass (ADR-0010). Turning it off stops ALL recurring analysis, nothing else.
        'tick_enabled' => (bool) env('MEMEOS_ANALYTICS_TICK', true),
    ],
];
