<?php

declare(strict_types=1);

return [
    'ffmpeg' => [
        'ffmpeg' => env('FFMPEG_BIN', '/usr/bin/ffmpeg'),
        'ffprobe' => env('FFPROBE_BIN', '/usr/bin/ffprobe'),
        'threads' => (int) env('RENDER_THREADS', 2),
        'timeout' => (int) env('RENDER_TIMEOUT', 3600),
        'proxy_height' => 540,
        'thumbnail_width' => 480,
    ],

    'queue' => [
        'default_max_attempts' => 3,
        'retry_backoff_seconds' => [30, 120, 600],
        'stale_reservation_seconds' => 300,
    ],

    'ai' => [
        'openai' => ['api_key' => env('OPENAI_API_KEY', '')],
        'anthropic' => ['api_key' => env('ANTHROPIC_API_KEY', '')],
    ],

    'mpesa' => [
        'env' => env('MPESA_ENV', 'sandbox'),
        'consumer_key' => env('MPESA_CONSUMER_KEY', ''),
        'consumer_secret' => env('MPESA_CONSUMER_SECRET', ''),
        'shortcode' => env('MPESA_SHORTCODE', ''),
        'passkey' => env('MPESA_PASSKEY', ''),
        'callback_url' => env('MPESA_CALLBACK_URL', ''),
    ],

    'mail' => [
        'from' => env('MAIL_FROM', 'no-reply@viddeo.local'),
    ],
];
