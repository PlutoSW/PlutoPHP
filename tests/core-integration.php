<?php

require dirname(__DIR__) . '/core/bootstrap.php';

use Pluto\Container;
use Pluto\Health;
use Pluto\Csrf;
use Pluto\Middleware;
use Pluto\Request;
use Pluto\Response;
use Pluto\Router;

function assertCore(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

class IntegrationDependency {}
class IntegrationController
{
    public function __construct(private IntegrationDependency $dependency) {}
    public function index(): string { return $this->dependency instanceof IntegrationDependency ? 'ok' : 'error'; }
}
class IntegrationMiddleware implements Middleware
{
    public function __construct(private IntegrationDependency $dependency) {}
    public function handle(Request $request, Closure $next) { return $next($request) . '-middleware'; }
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/integration';
$request = new Request();
$response = new Response();
$container = new Container();
$router = new Router($request, $response, $container);
$router->addRoute('GET', '/integration', [IntegrationController::class, 'index'], [IntegrationMiddleware::class]);
assertCore($router->dispatch() === 'ok-middleware', 'Controller and middleware dependency injection failed');

session_start();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/submit';
$router->addRoute('POST', '/submit', fn() => 'accepted', [\Pluto\Middleware\CsrfMiddleware::class]);
$denied = $router->dispatch();
assertCore(http_response_code() === 403 && str_contains((string) $denied, 'CSRF'), 'Missing CSRF token accepted');
$_POST['_token'] = Csrf::token();
assertCore($router->dispatch() === 'accepted', 'Valid CSRF token rejected');
unset($_POST['_token']);
session_destroy();

$checks = (new Health())->check([]);
assertCore($checks === ['application' => 'ok'], 'Liveness check failed');
try {
    (new Health())->check(['unknown']);
    throw new RuntimeException('Unknown health check accepted');
} catch (InvalidArgumentException $expected) {}

echo "Core integration tests passed\n";
