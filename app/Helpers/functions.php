<?php

declare(strict_types=1);

use App\Core\App;
use App\Core\Config;
use App\Core\Env;

if (!function_exists('base_path')) {
    function base_path(string $path = ''): string
    {
        $base = defined('VIDDEO_BASE_PATH') ? VIDDEO_BASE_PATH : dirname(__DIR__, 2);
        return $path === '' ? $base : $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return Env::get($key, $default);
    }
}

if (!function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        return App::getInstance()->get(Config::class)->get($key, $default);
    }
}

if (!function_exists('app')) {
    /**
     * @template T
     * @param class-string<T>|null $id
     * @return ($id is null ? App : T)
     */
    function app(?string $id = null): mixed
    {
        $app = App::getInstance();
        return $id === null ? $app : $app->get($id);
    }
}

if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('url')) {
    function url(string $path = ''): string
    {
        return rtrim((string) config('app.url'), '/') . '/' . ltrim($path, '/');
    }
}

if (!function_exists('asset')) {
    function asset(string $path): string
    {
        $file = base_path('public/assets/' . ltrim($path, '/'));
        $version = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : '0';
        return '/assets/' . ltrim($path, '/') . '?v=' . $version;
    }
}

if (!function_exists('now')) {
    function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}

if (!function_exists('format_bytes')) {
    function format_bytes(int|float $bytes, int $precision = 1): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max(0, (float) $bytes);
        $pow = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $pow = min($pow, count($units) - 1);
        return round($bytes / (1024 ** $pow), $precision) . ' ' . $units[$pow];
    }
}
