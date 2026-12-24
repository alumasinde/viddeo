<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Exceptions\ForbiddenException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\AuthorizationService;
use Closure;

/** Usage: 'permission:templates.manage' */
final class RequirePermission implements Middleware
{
    public function __construct(private AuthorizationService $authz)
    {
    }

    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        $user = $request->attribute('user');
        foreach ($params as $permission) {
            if ($user === null || !$this->authz->userHasPermission($user, $permission)) {
                throw new ForbiddenException();
            }
        }
        return $next($request);
    }
}
