<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\Request;
use App\Core\Http\Response;
use Closure;

final class RedirectIfAuthenticated implements Middleware
{
    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        if ($request->attribute('user') !== null) {
            return Response::redirect('/dashboard');
        }
        return $next($request);
    }
}
