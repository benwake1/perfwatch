<?php

return [
    'clickhouse' => [
        'url' => env('CLICKHOUSE_URL', 'http://clickhouse:8123'),
        'database' => env('CLICKHOUSE_DB', 'perf'),
        'user' => env('CLICKHOUSE_USER', 'perf'),
        'password' => env('CLICKHOUSE_PASSWORD', ''),
    ],

    // Where backups are written inside the containers (./backups on the server).
    'backup_dir' => env('BACKUP_DIR', '/backups'),

    // Google CrUX API key (https://developer.chrome.com/docs/crux/guides/crux-api).
    'crux_key' => env('CRUX_API_KEY'),

    // Optional single sign-on. A provider shows on the login page once its
    // client id and secret are set. People whose email domain is listed in
    // SSO_ALLOWED_DOMAINS get a viewer account on first sign-in; anyone else
    // needs an admin to add them first.
    'sso' => [
        'google' => [
            'client_id' => env('GOOGLE_CLIENT_ID'),
            'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        ],
        'github' => [
            'client_id' => env('GITHUB_CLIENT_ID'),
            'client_secret' => env('GITHUB_CLIENT_SECRET'),
        ],
        'domains' => array_values(array_filter(array_map(
            fn ($d) => strtolower(trim($d)),
            explode(',', (string) env('SSO_ALLOWED_DOMAINS', '')),
        ))),
    ],

    // Redis lists shared with the lab worker.
    'beacon_queue' => 'perf:beacons',
    'lab_queue' => 'perf:lab_jobs',

    // How many beacons one flush moves into ClickHouse at most.
    'flush_batch' => (int) env('PERF_FLUSH_BATCH', 5000),

    // How long the status page's "Send a test page view" waits for it to reach ClickHouse.
    'test_beacon_wait' => 20,

    // Core Web Vitals thresholds: [good up to, poor above].
    'thresholds' => [
        'lcp' => [2500, 4000],
        'inp' => [200, 500],
        'cls' => [0.1, 0.25],
        'fcp' => [1800, 3000],
        'ttfb' => [800, 1800],
    ],
];
