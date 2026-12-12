<?php

require dirname(__DIR__) . '/core/bootstrap.php';

use Pluto\Request;
use Pluto\Response;
use Pluto\Router;
use Pluto\Middleware;

function routerCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class RouterTestMiddleware implements Middleware
{
    public static bool $seen = false;

    public function handle(Request $request, \Closure $next): mixed
    {
        self::$seen = true;
        return $next($request);
    }
}

$request = new Request();
$response = new Response();
$router = new Router($request, $response);
$router->addRoute('get', '/items/{<int>$id}', fn (string $id) => "item:$id", [RouterTestMiddleware::class], 'items.read');

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/items/42?ignored=yes';
$result = $router->dispatch();
routerCheck($result === 'item:42', 'Typed route parameter was not passed to its callback');
routerCheck(RouterTestMiddleware::$seen, 'Route middleware was not executed');
routerCheck($request->permission === 'items.read', 'Route permission was not attached to the request');

$router->addRoute('POST', '/items', fn () => 'created');
$router->addRoute('GET', '/items', fn () => 'list', permission: 'items.read');
routerCheck($router->listPermissions() === ['items.read' => 2], 'Scalar route permissions were counted incorrectly');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/items';
routerCheck($router->dispatch() === 'created', 'Static route dispatch failed');

echo "Router tests passed\n";
