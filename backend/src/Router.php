<?php

declare(strict_types=1);

namespace App;

use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Middleware\Auth;
use App\Middleware\TenantAccess;

/**
 * Router sederhana: method + pola path, mis. GET /api/v1/tenants/{id}.
 *
 * Opsi per route:
 *  - auth   (bool, default true)  wajib login
 *  - role   (string|null)         mis. 'admin'
 *  - tenant (string|null)         nama parameter id tenant yang dicek TenantAccess
 */
final class Router
{
    /** @var list<array{method: string, regex: string, handler: array{0: class-string, 1: string}, options: array<string, mixed>}> */
    private array $routes = [];

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param array<string, mixed> $options
     */
    public function add(string $method, string $pattern, array $handler, array $options = []): void
    {
        $regex = '#^' . preg_replace('#\{([a-z_]+)\}#', '(?P<$1>[^/]+)', rtrim($pattern, '/')) . '$#';
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => $regex,
            'handler' => $handler,
            'options' => $options + ['auth' => true, 'role' => null, 'tenant' => null],
        ];
    }

    public function dispatch(Request $request): Response
    {
        if ($request->method === 'OPTIONS') {
            return Response::noContent();
        }

        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $request->path, $m) !== 1) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $request->method) {
                continue;
            }

            $request->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            $options = $route['options'];
            if ($options['auth']) {
                Auth::authenticate($request);
            }
            if ($options['role'] !== null) {
                Auth::requireRole($request, $options['role']);
            }
            if ($options['tenant'] !== null) {
                TenantAccess::check($request, $request->intParam($options['tenant']));
            }

            [$class, $method] = $route['handler'];
            return (new $class())->$method($request);
        }

        if ($pathMatched) {
            throw new HttpException(405, 'METHOD_NOT_ALLOWED', 'Method tidak didukung untuk endpoint ini');
        }
        throw new HttpException(404, 'NOT_FOUND', 'Endpoint tidak ditemukan');
    }
}
