<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Exceptions\AuthenticationException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use Closure;

final class Authenticate implements Middleware
{
    public function __construct(private Session $session)
    {
    }

    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        if ($request->attribute('user') === null) {
            if (!$request->wantsJson() && $request->isMethod('GET')) {
                $this->session->put('intended', $request->path());
                return Response::redirect('/login');
            }
            throw new AuthenticationException();
        }
        return $next($request);
    }
}
