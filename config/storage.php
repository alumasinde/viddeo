<?php

declare(strict_types=1);

/*
 * Storage areas are kept separate so that permanent user files, generated
 * previews, export outputs and temporary render files can have their own
 * retention and cleanup policies.
 */
return [
    'driver' => env('STORAGE_DRIVER', 'local'),

    'disks' => [
        'uploads' => ['driver' => 'local', 'root' => base_path('storage/uploads')],
        'projects' => ['driver' => 'local', 'root' => base_path('storage/projects')],
        'previews' => ['driver' => 'local', 'root' => base_path('storage/previews')],
        'exports' => ['driver' => 'local', 'root' => base_path('storage/exports')],
        'temporary' => ['driver' => 'local', 'root' => base_path('storage/temporary')],
    ],

    's3' => [
        'endpoint' => env('S3_ENDPOINT', ''),
        'region' => env('S3_REGION', 'us-east-1'),
        'bucket' => env('S3_BUCKET', ''),
        'key' => env('S3_KEY', ''),
        'secret' => env('S3_SECRET', ''),
        'path_style' => (bool) env('S3_PATH_STYLE', true),
    ],

    'uploads' => [
        'chunk_size' => 5 * 1024 * 1024,
        'session_ttl_hours' => 24,
        // Hard ceiling; plan entitlements (upload.max_file_mb) apply below this.
        'absolute_max_bytes' => 4 * 1024 * 1024 * 1024,
        'allowed' => [
            'image' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/svg+xml'],
            'video' => ['video/mp4', 'video/webm', 'video/quicktime', 'video/x-matroska', 'video/x-msvideo'],
            'audio' => ['audio/mpeg', 'audio/wav', 'audio/x-wav', 'audio/ogg', 'audio/webm', 'audio/aac', 'audio/mp4', 'audio/x-m4a', 'audio/flac'],
            'font' => ['font/ttf', 'font/otf', 'font/woff', 'font/woff2', 'application/font-sfnt', 'application/x-font-ttf', 'application/vnd.ms-opentype'],
        ],
    ],

    'retention' => [
        'temporary_hours' => 24,
        'exports_days' => 30,
        'trash_days' => 30,
        'stale_upload_hours' => 24,
    ],
];
