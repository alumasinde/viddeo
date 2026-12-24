<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use Closure;

final class StartSession implements Middleware
{
    public function __construct(private Session $session)
    {
    }

    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        // Token-authenticated API calls are stateless.
        if ($request->bearerToken() === null) {
            $this->session->start($request);
        }
        return $next($request);
    }
}
