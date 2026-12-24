<?php

declare(strict_types=1);

use App\Core\App;
use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Env;
use App\Core\ErrorHandler;
use App\Core\Http\DatabaseSessionHandler;
use App\Core\Http\Router;
use App\Core\Http\Session;
use App\Core\Storage\StorageManager;
use App\Core\Support\Crypto;
use App\Core\Support\Logger;
use App\Core\View;

if (!defined('VIDDEO_BASE_PATH')) {
    define('VIDDEO_BASE_PATH', dirname(__DIR__));
}

$autoload = VIDDEO_BASE_PATH . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    // Fallback PSR-4 autoloader so the app runs without `composer install`.
    require VIDDEO_BASE_PATH . '/app/Helpers/functions.php';
    spl_autoload_register(static function (string $class): void {
        foreach (['App\\' => '/app/', 'Tests\\' => '/tests/'] as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                $file = VIDDEO_BASE_PATH . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        }
    });
}

Env::load(VIDDEO_BASE_PATH . '/.env');

$app = new App();
App::setInstance($app);
$app->instance(App::class, $app);
$app->instance(\App\Core\Container::class, $app);

$config = Config::fromDirectory(VIDDEO_BASE_PATH . '/config');
$app->instance(Config::class, $config);
date_default_timezone_set('UTC');

$app->singleton(Logger::class, fn () => new Logger((string) $config->get('app.paths.logs')));
$app->singleton(Database::class, fn () => new Database((array) $config->get('database')));
$app->singleton(StorageManager::class, fn () => new StorageManager((array) $config->get('storage')));
$app->singleton(Crypto::class, fn () => new Crypto((string) $config->get('app.key')));
$app->singleton(View::class, fn () => new View((string) $config->get('app.paths.views')));
$app->singleton(Router::class, fn (App $a) => new Router($a));
$app->singleton(Session::class, fn (App $a) => new Session(
    PHP_SAPI === 'cli' ? null : new DatabaseSessionHandler($a->get(Database::class), (int) $config->get('app.session.lifetime'))
));
$app->singleton(ErrorHandler::class, fn (App $a) => new ErrorHandler($a));

if (PHP_SAPI === 'cli') {
    // Console commands and workers have no HTTP request; services that record request context get a neutral one.
    $app->instance(\App\Core\Http\Request::class, new \App\Core\Http\Request('CLI', '/', server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'viddeo-cli']));
}

require VIDDEO_BASE_PATH . '/bootstrap/services.php';

return $app;
