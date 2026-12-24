<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Exceptions\CsrfException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use Closure;

/**
 * Validates the CSRF token on state-changing requests made with a session
 * cookie. Bearer-token API calls are exempt (no ambient credentials).
 */
final class VerifyCsrfToken implements Middleware
{
    public function __construct(private Session $session)
    {
    }

    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) || $request->attribute('auth_via') === 'token') {
            return $next($request);
        }
        $token = $request->header('X-CSRF-Token') ?? (string) ($request->input('_token') ?? '');
        if (!is_string($token) || $token === '' || !hash_equals($this->session->csrfToken(), $token)) {
            throw new CsrfException();
        }
        return $next($request);
    }
}
