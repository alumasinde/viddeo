<?php

declare(strict_types=1);

/**
 * Service bindings that cannot be autowired (interfaces, configured instances).
 *
 * @var App\Core\App $app
 */

use App\Services\Media\FFmpeg;

$app->singleton(FFmpeg::class, fn () => new FFmpeg((array) config('services.ffmpeg')));
