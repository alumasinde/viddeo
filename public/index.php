<?php

declare(strict_types=1);

// Built-in dev server: let it serve real static files directly.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_file($file) && !str_ends_with($file, '.php')) {
        return false;
    }
}

$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->get(App\Core\ErrorHandler::class)->register();

$kernel = $app->get(App\Core\Kernel::class);
$response = $kernel->handle(App\Core\Http\Request::fromGlobals());
$response->send();
