<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\View;
use App\Services\AuthService;
use Closure;

/** Resolves the current user from the session or a Bearer API token. */
final class ResolveUser implements Middleware
{
    public function __construct(private Session $session, private AuthService $auth, private View $view)
    {
    }

    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        $user = null;
        $token = $request->bearerToken();
        if ($token !== null) {
            $user = $this->auth->userFromApiToken($token);
            $request->setAttribute('auth_via', 'token');
        } elseif (($id = $this->session->get('user_id')) !== null) {
            $user = $this->auth->findActiveUser((int) $id);
            if ($user === null) {
                $this->session->invalidate();
            }
            $request->setAttribute('auth_via', 'session');
        }
        if ($user !== null) {
            $request->setAttribute('user', $user);
        }
        $this->view->share('currentUser', $user);
        $this->view->share('csrfToken', $token === null ? $this->session->csrfToken() : '');
        $this->view->share('session', $this->session);
        $this->view->share('request', $request);
        return $next($request);
    }
}
