<?php

require dirname(__DIR__) . '/core/bootstrap.php';

use Pluto\Container;
use Pluto\Csrf;
use Pluto\Logger;
use Pluto\Request;
use Pluto\Response;
use Pluto\Validation;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class TestDependency {}
class TestService
{
    public function __construct(public TestDependency $dependency) {}
}
class TestCycleA
{
    public function __construct(TestCycleB $b) {}
}
class TestCycleB
{
    public function __construct(TestCycleA $a) {}
}

$container = new Container();
$container->bind(TestDependency::class, fn() => new TestDependency(), true);
$service = $container->get(TestService::class);
check($service->dependency === $container->get(TestDependency::class), 'Singleton resolution failed');
try {
    $container->get(TestCycleA::class);
    throw new RuntimeException('Circular dependency was not detected');
} catch (RuntimeException $exception) {
    check(str_contains($exception->getMessage(), 'Circular dependency'), 'Unexpected resolution error');
}

$path = tempnam(sys_get_temp_dir(), 'pluto-log-');
if ($path === false) {
    throw new RuntimeException('Cannot create temporary log');
}
try {
    (new Logger($path))->log('info', 'test', ['key' => 'value']);
    $entry = json_decode(trim(file_get_contents($path)), true, 512, JSON_THROW_ON_ERROR);
    check($entry['level'] === 'info' && $entry['context']['key'] === 'value', 'Invalid log entry');
} finally {
    unlink($path);
}

$response = new Response();
$success = json_decode((string) $response->apiSuccess(['id' => 1]), true, 512, JSON_THROW_ON_ERROR);
check($success['success'] === true && $success['data']['id'] === 1, 'Invalid API success response');
$error = json_decode((string) $response->apiError('Invalid', 400, ['field' => 'required']), true, 512, JSON_THROW_ON_ERROR);
check($error['success'] === false && $error['error']['details']['field'] === 'required', 'Invalid API error response');

$_SERVER['HTTP_X_PLUTO_TEST'] = 'present';
check((new Request())->getHeader('x-pluto-test') === 'present', 'Header names must be case insensitive');
unset($_SERVER['HTTP_X_PLUTO_TEST']);

$validation = new Validation(['email' => 'bad', 'age' => 17], [
    'email' => 'required|email',
    'age' => 'integer|min:18',
]);
check($validation->fails() && isset($validation->errors()['email'], $validation->errors()['age']), 'Validation failed to reject invalid data');
check((new Validation(['email' => 'a@example.com'], ['email' => 'required|email']))->passes(), 'Validation rejected valid data');

session_start();
$token = Csrf::token();
check(Csrf::verify($token) && !Csrf::verify('invalid'), 'CSRF verification failed');
Csrf::regenerate();
check(!Csrf::verify($token), 'CSRF token was not rotated');
session_destroy();

echo "Core tests passed\n";
