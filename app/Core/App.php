<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class App extends Container
{
    private static ?App $instance = null;

    public static function getInstance(): App
    {
        if (self::$instance === null) {
            throw new RuntimeException('Application has not been bootstrapped.');
        }
        return self::$instance;
    }

    public static function setInstance(?App $app): void
    {
        self::$instance = $app;
    }

    public function isProduction(): bool
    {
        return $this->get(Config::class)->get('app.env') === 'production';
    }

    public function isDebug(): bool
    {
        return (bool) $this->get(Config::class)->get('app.debug');
    }
}
