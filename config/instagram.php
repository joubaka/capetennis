<?php

return [
    // Only explicitly reviewed private batches may replace the normal monthly comparison.
    'monthly_reconstructions' => [
        '2026-12' => ['batch' => 'ctr-december-591543f4', 'start' => '2026-12-06', 'end' => '2026-12-29'],
    ],
    'login_mode' => env('INSTAGRAM_WRAP_LOGIN_MODE', 'instagram'),
    'account' => env('INSTAGRAM_WRAP_ACCOUNT_ID'),
    'business' => env('INSTAGRAM_WRAP_BUSINESS_ID'),
    'username' => env('INSTAGRAM_WRAP_USERNAME'),
    'token' => env('INSTAGRAM_WRAP_ACCESS_TOKEN'),
    'version' => env('INSTAGRAM_WRAP_API_VERSION'),
    'weekly_auto_publish_from' => env('INSTAGRAM_WRAP_AUTO_PUBLISH_FROM'),
    'monthly_auto_publish_from' => env('INSTAGRAM_MOVERS_AUTO_PUBLISH_FROM'),
    'friday_auto_publish_from' => env('INSTAGRAM_FRIDAY_ENTRIES_AUTO_PUBLISH_FROM'),
];
