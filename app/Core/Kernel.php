<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Router;
use App\Middleware;
use Throwable;

final class Kernel
{
    /** Middleware applied to every request. */
    private const GLOBAL = [
        Middleware\SecurityHeaders::class,
        Middleware\StartSession::class,
        Middleware\ResolveUser::class,
    ];

    public function __construct(private App $app, private Router $router)
    {
        $router->aliasMiddleware([
            'auth' => Middleware\Authenticate::class,
            'guest' => Middleware\RedirectIfAuthenticated::class,
            'csrf' => Middleware\VerifyCsrfToken::class,
            'throttle' => Middleware\ThrottleRequests::class,
            'admin' => Middleware\RequireAdmin::class,
            'permission' => Middleware\RequirePermission::class,
        ]);
        (require base_path('routes/web.php'))($router);
        (require base_path('routes/api.php'))($router);
    }

    public function handle(Request $request): Response
    {
        $this->app->instance(Request::class, $request);
        try {
            return $this->router->runPipeline($request, self::GLOBAL, fn (Request $r) => $this->router->dispatch($r));
        } catch (Throwable $e) {
            return $this->app->get(ErrorHandler::class)->render($e, $request);
        }
    }
}
