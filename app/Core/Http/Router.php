<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Container;
use App\Core\Exceptions\HttpException;
use App\Core\Exceptions\NotFoundException;
use Closure;

final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, params: list<string>, handler: mixed, middleware: list<string>, name: ?string}> */
    private array $routes = [];

    /** @var list<array{prefix: string, middleware: list<string>}> */
    private array $groupStack = [];

    /** @var array<string, string> middleware aliases => class */
    private array $aliases = [];

    public function __construct(private Container $container)
    {
    }

    /** @param array<string, string> $aliases */
    public function aliasMiddleware(array $aliases): void
    {
        $this->aliases = array_merge($this->aliases, $aliases);
    }

    public function get(string $path, mixed $handler, ?string $name = null): self
    {
        return $this->add('GET', $path, $handler, $name);
    }

    public function post(string $path, mixed $handler, ?string $name = null): self
    {
        return $this->add('POST', $path, $handler, $name);
    }

    public function put(string $path, mixed $handler, ?string $name = null): self
    {
        return $this->add('PUT', $path, $handler, $name);
    }

    public function patch(string $path, mixed $handler, ?string $name = null): self
    {
        return $this->add('PATCH', $path, $handler, $name);
    }

    public function delete(string $path, mixed $handler, ?string $name = null): self
    {
        return $this->add('DELETE', $path, $handler, $name);
    }

    /** @param array{prefix?: string, middleware?: list<string>} $attributes */
    public function group(array $attributes, Closure $callback): void
    {
        $this->groupStack[] = [
            'prefix' => $attributes['prefix'] ?? '',
            'middleware' => $attributes['middleware'] ?? [],
        ];
        $callback($this);
        array_pop($this->groupStack);
    }

    public function add(string $method, string $path, mixed $handler, ?string $name = null): self
    {
        $prefix = '';
        $middleware = [];
        foreach ($this->groupStack as $group) {
            $prefix .= '/' . trim($group['prefix'], '/');
            $middleware = array_merge($middleware, $group['middleware']);
        }
        $full = '/' . trim(preg_replace('#/+#', '/', $prefix . '/' . trim($path, '/')) ?? '', '/');
        $params = [];
        $regex = preg_replace_callback('#\{([a-zA-Z_]+)(?::([^}]+))?\}#', function ($m) use (&$params) {
            $params[] = $m[1];
            return '(' . ($m[2] ?? '[^/]+') . ')';
        }, $full);
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $full,
            'regex' => '#^' . $regex . '$#',
            'params' => $params,
            'handler' => $handler,
            'middleware' => $middleware,
            'name' => $name,
        ];
        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function routes(): array
    {
        return $this->routes;
    }

    public function dispatch(Request $request): Response
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path(), $matches)) {
                continue;
            }
            $method = $request->method() === 'HEAD' ? 'GET' : $request->method();
            if ($route['method'] !== $method) {
                $allowed[] = $route['method'];
                continue;
            }
            array_shift($matches);
            $request->setRouteParams(array_combine($route['params'], array_map('strval', $matches)) ?: []);
            $request->setAttribute('route', $route['pattern']);
            return $this->runPipeline($request, $route['middleware'], fn (Request $r) => $this->callHandler($route['handler'], $r));
        }
        if ($allowed !== []) {
            throw new HttpException(405, '', ['Allow' => implode(', ', array_unique($allowed))]);
        }
        throw new NotFoundException();
    }

    /** @param list<string> $middleware */
    public function runPipeline(Request $request, array $middleware, Closure $destination): Response
    {
        $pipeline = array_reduce(
            array_reverse($middleware),
            function (Closure $next, string $spec) {
                return function (Request $request) use ($next, $spec) {
                    [$name, $args] = array_pad(explode(':', $spec, 2), 2, null);
                    $class = $this->aliases[$name] ?? $name;
                    $instance = $this->container->get($class);
                    $params = $args === null ? [] : explode(',', $args);
                    return $instance->handle($request, $next, ...$params);
                };
            },
            $destination
        );
        return $pipeline($request);
    }

    private function callHandler(mixed $handler, Request $request): Response
    {
        if (is_array($handler) && count($handler) === 2 && is_string($handler[0])) {
            $controller = $this->container->get($handler[0]);
            $result = $controller->{$handler[1]}($request);
        } elseif ($handler instanceof Closure) {
            $result = $handler($request);
        } else {
            throw new \LogicException('Invalid route handler.');
        }
        if ($result instanceof Response) {
            return $result;
        }
        if (is_array($result)) {
            return Response::json($result);
        }
        return Response::html((string) $result);
    }
}
