<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Exceptions\TooManyRequestsException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Support\RateLimiter;
use Closure;

/** Usage in routes: 'throttle:60,1' = 60 requests per 1 minute per user/IP. */
final class ThrottleRequests implements Middleware
{
    public function __construct(private RateLimiter $limiter)
    {
    }

    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        $max = (int) ($params[0] ?? 60);
        $minutes = (int) ($params[1] ?? 1);
        $who = $request->attribute('user')['id'] ?? $request->ip();
        $key = 'throttle:' . $who . ':' . ($request->attribute('route') ?? $request->path()) . ':' . $request->method();
        $hits = $this->limiter->hit($key, $minutes * 60);
        if ($hits > $max) {
            throw new TooManyRequestsException($this->limiter->availableIn($key));
        }
        $response = $next($request);
        $response->header('X-RateLimit-Limit', (string) $max);
        $response->header('X-RateLimit-Remaining', (string) max(0, $max - $hits));
        return $response;
    }
}
