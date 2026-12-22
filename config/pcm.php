<?php

return [
    // Shared secret POS server uses to obtain a PCM token for a logged-in POS user (server-to-server only).
    'pos_sso_key'          => env('PCM_POS_SSO_KEY'),
    'token_ttl_hours'      => (int) env('PCM_TOKEN_TTL_HOURS', 12),
    'allow_password_login' => (bool) env('PCM_ALLOW_PASSWORD_LOGIN', false), // test/standalone only

    'attachment_disk'      => env('PCM_ATTACHMENT_DISK', 'local'),

    'fusion' => [
        'driver'       => env('PCM_FUSION_DRIVER', 'mock'),   // mock | http
        'base_url'     => env('PCM_FUSION_BASE_URL'),
        'username'     => env('PCM_FUSION_USERNAME'),
        'password'     => env('PCM_FUSION_PASSWORD'),
        'timeout'      => (int) env('PCM_FUSION_TIMEOUT', 60),
        // Endpoint paths are placeholders; final contract to be confirmed with Trangile.
        'balance_path' => env('PCM_FUSION_BALANCE_PATH', '/pcm/balances'),
        'journal_path' => env('PCM_FUSION_JOURNAL_PATH', '/pcm/journals'),
        'status_path'  => env('PCM_FUSION_STATUS_PATH', '/pcm/journal-status'),
        'ledger'       => env('PCM_FUSION_LEDGER', 'M99 Primary Ledger'),
        'mock_file'    => storage_path('app/pcm_mock_fusion.json'),
    ],

    'schedule' => [
        'balance_sync'   => env('PCM_SCHEDULE_BALANCE_SYNC', '06:00'),
        'sla_reminder'   => env('PCM_SCHEDULE_SLA', '09:00'),
        'cutover_notice' => env('PCM_SCHEDULE_CUTOVER', '08:00'),
    ],
];
