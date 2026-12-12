<?php

namespace Pluto;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
class Route
{
    public function __construct(
        public string $path,
        public string $method = 'GET',
        public array $middleware = [],
        public string|array $permission = ""
    ) {}
}

class Router
{
    protected array $routes = [];
    protected Request $request;
    protected Response $response;
    protected ?string $globalMiddleware = null;
    protected array $middleware = [];
    protected Container $container;

    public function __construct(Request $request, Response $response, ?Container $container = null)
    {
        $this->request = $request;
        $this->response = $response;
        $this->container = $container ?? new Container();
        $this->container->instance(Request::class, $request);
        $this->container->instance(Response::class, $response);
    }

    public function setGlobalMiddleware(string $middlewareClass): void
    {
        $this->globalMiddleware = $middlewareClass;
    }

    public function addGlobalMiddleware(string $middlewareClass): void
    {
        $this->middleware[] = $middlewareClass;
    }

    public function dispatchPreflight(): mixed
    {
        return $this->executeCallback(fn() => $this->response->apiError('CORS preflight denied.', 403));
    }

    public function listPermissions()
    {
        $permissions = [];
        foreach ($this->routes as $key => $routes) {
            foreach ($routes as $path => $route) {
                $perm = $route['permission'];
                if ($perm) {
                    if (\is_array($perm)) {
                        foreach ($perm as $p) {
                            if (isset($permissions[$p])) {
                                $permissions[$p] = $permissions[$p] + 1;
                            } else {
                                $permissions[$p] = 1;
                            }
                        }
                    } else {
                        $permissions[$perm] = ($permissions[$perm] ?? 0) + 1;
                    }
                }
            }
        }
        return $permissions;
    }

    public function registerRoutesFromController(string $controllerClass)
    {
        $reflectionClass = new \ReflectionClass($controllerClass);

        foreach ($reflectionClass->getMethods() as $method) {
            $attributes = $method->getAttributes(Route::class);

            foreach ($attributes as $attribute) {
                $route = $attribute->newInstance();
                $this->addRoute($route->method, $route->path, [$controllerClass, $method->getName()], $route->middleware, $route->permission);
            }
        }
    }

    public function addRoute(string $method, string $path, $callback, array $middleware = [], string|array $permission = "")
    {
        $this->routes[\strtoupper($method)][$path]['callback'] = $callback;
        $this->routes[\strtoupper($method)][$path]['middleware'] = $middleware;
        $this->routes[\strtoupper($method)][$path]['permission'] = $permission;
    }

    public function dispatch()
    {

        $path = $this->request->getPath();
        $method = $this->request->getMethod();
        $routeInfo = $this->routes[$method][$path] ?? false;
        $callback = $routeInfo['callback'] ?? false;

        if ($callback === false) {

            foreach ($this->routes[$method] ?? [] as $routePath => $cb) {
                if (strpos($routePath, '{') !== false) {

                    $pattern = preg_replace_callback(
                        '/\{(\?)?(?:<(\w+)>)?\$?(\w+)\}/',
                        function ($matches) {
                            $optional = $matches[1] === '?';
                            $type = $matches[2] ?? 'any';
                            $name = $matches[3];

                            $regexPart = match ($type) {
                                'int' => '[0-9]+',
                                'str' => '[a-zA-Z]+',
                                'alpha' => '[a-zA-Z]+',
                                'alphanum' => '[a-zA-Z0-9]+',
                                default => '.+',
                            };

                            return ($optional ? '(?:' : '') . '(?P<' . $name . '>' . $regexPart . ')' . ($optional ? ')?' : '');
                        },
                        $routePath
                    );

                    if (preg_match("#^$pattern$#", $path, $matches)) {
                        $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                        $callback = $cb['callback'];
                        $middleware = $cb['middleware'];
                        $permission = $cb['permission'] ?? "";
                        $return = $this->executeCallback($callback, $params, $middleware, $permission);
                        if ($return !== null) {
                            return $return;
                        }
                    }
                }
            }
            $this->response->setStatusCode(404);
            return $this->response->view('errors.404', ['view' => $path]);
        }
        $middleware = $routeInfo['middleware'] ?? "";
        $permission = $routeInfo['permission'] ?? "";

        return $this->executeCallback($callback, [], $middleware, $permission);
    }

    private function executeCallback($callback, array $params = [], array $middleware = [], string|array $permission = "")
    {
        $this->request->permission = $permission;
        $finalRequest = function () use ($callback, $params) {
            if (is_array($callback)) {
                $controller = $this->container->get($callback[0]);
                $method = $callback[1];
                return call_user_func_array([$controller, $method], $params);
            }
            return call_user_func($callback, ...array_values($params));
        };

        $middlewaresToRun = isset($middleware["skip"]) ? [] : $this->middleware;
        if ($this->globalMiddleware && class_exists($this->globalMiddleware) && !isset($middleware["skip"])) {
            $middlewaresToRun[] = $this->globalMiddleware;
        }

        if (count($middleware) && !isset($middleware["skip"])) {
            $middlewaresToRun = array_merge($middlewaresToRun, $middleware);
        }
        $pipeline = array_reduce(
            array_reverse($middlewaresToRun),
            function ($next, $middlewareClass) {
                return function ($request) use ($next, $middlewareClass) {
                    $middleware = $this->container->get($middlewareClass);
                    if (!$middleware instanceof Middleware) {
                        throw new \RuntimeException("Invalid middleware: {$middlewareClass}");
                    }
                    return $middleware->handle($request, $next);
                };
            },
            $finalRequest
        );

        return $pipeline($this->request);
    }
}
