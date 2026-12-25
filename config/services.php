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
        // Offline speech engines (scripts/install-local-ai.sh): no API key, nothing leaves the server.
        'local' => [
            'whisper_bin' => env('LOCAL_WHISPER_BIN', ''),
            'whisper_model' => env('LOCAL_WHISPER_MODEL', ''),
            'piper_bin' => env('LOCAL_PIPER_BIN', ''),
            'piper_voices' => env('LOCAL_PIPER_VOICES', ''),
            'threads' => (int) env('LOCAL_AI_THREADS', 4),
            'timeout' => (int) env('LOCAL_AI_TIMEOUT', 1800),
        ],
    ],

    'mpesa' => [
        'env' => env('MPESA_ENV', 'sandbox'),
        'consumer_key' => env('MPESA_CONSUMER_KEY', ''),
        'consumer_secret' => env('MPESA_CONSUMER_SECRET', ''),
        'shortcode' => env('MPESA_SHORTCODE', ''),
        'passkey' => env('MPESA_PASSKEY', ''),
        'callback_url' => env('MPESA_CALLBACK_URL', env('APP_URL', '')),
        'transaction_type' => env('MPESA_TRANSACTION_TYPE', 'CustomerPayBillOnline'),
        'till' => env('MPESA_TILL', ''),
        // Development only: fake STK prompts confirmed by a queued job, no Safaricom calls.
        'simulate' => (bool) env('MPESA_SIMULATE', false),
    ],

    'mail' => [
        'from' => env('MAIL_FROM', 'no-reply@viddeo.local'),
    ],
];
