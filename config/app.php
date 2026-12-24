<?php

declare(strict_types=1);

return [
    'name' => env('APP_NAME', 'Viddeo'),
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/'),
    'key' => env('APP_KEY', ''),
    'timezone' => env('APP_TIMEZONE', 'UTC'),

    'session' => [
        'name' => env('SESSION_NAME', 'viddeo_session'),
        'lifetime' => (int) env('SESSION_LIFETIME', 7200),
        'secure' => (bool) env('SESSION_SECURE', false),
        'same_site' => 'Lax',
    ],

    'security' => [
        'login_max_attempts' => 5,
        'login_decay_seconds' => 900,
        'api_rate_limit_per_minute' => 240,
        'password_min_length' => 10,
    ],

    'paths' => [
        'views' => base_path('resources/views'),
        'logs' => base_path('storage/logs'),
        'cache' => base_path('storage/cache'),
        'migrations' => base_path('database/migrations'),
        'seeds' => base_path('database/seeds'),
    ],
];
