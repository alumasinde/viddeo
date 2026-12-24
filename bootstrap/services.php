<?php

declare(strict_types=1);

/**
 * Service bindings that cannot be autowired (interfaces, configured instances).
 *
 * @var App\Core\App $app
 */

use App\Services\Media\FFmpeg;

$app->singleton(FFmpeg::class, fn () => new FFmpeg((array) config('services.ffmpeg')));

$app->singleton(App\Services\Editor\DocumentService::class, fn () => new App\Services\Editor\DocumentService(
    (int) config('editor.schema_version', 1),
    (int) config('editor.max_document_bytes', 5242880),
    (int) config('editor.max_elements_per_page', 1000),
    (int) config('editor.max_tracks', 30),
    (int) config('editor.max_clips', 2000),
));
