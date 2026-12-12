<?php

namespace Pluto;

class Application
{
    protected Router $router;
    protected Request $request;
    protected Response $response;
    protected Lang $lang;
    protected Container $container;

    public function __construct()
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params([
                'httponly' => true,
                'secure' => filter_var($_ENV['SESSION_SECURE'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'samesite' => $_ENV['SESSION_SAME_SITE'] ?? 'Lax',
            ]);
            session_start();
        }

        $this->request = new Request();
        $this->response = new Response();
        $this->container = new Container();
        $this->router = new Router($this->request, $this->response, $this->container);
        $this->container->instance(Container::class, $this->container);
        $this->container->instance(Request::class, $this->request);
        $this->container->instance(Response::class, $this->response);
        $this->container->instance(Router::class, $this->router);
        $GLOBALS['container'] = $this->container;

        $this->lang = new Lang($_ENV['APP_LANG'] ?? 'en', $_ENV['APP_FALLBACK_LANG'] ?? 'en');
        Lang::setInstance($this->lang);
        $GLOBALS['lang'] = $this->lang->getLocale();
        $GLOBALS['request'] = $this->request;
        $GLOBALS['router'] = $this->router;
    }

    public function run()
    {
        try {
            $this->registerGlobalMiddleware();
            $this->systemRoute();
            $this->registerRoutesFromControllers(BASE_PATH . '/app/Controllers');
            $content = $this->enabled('CORS_ENABLED') && $this->request->getMethod() === 'OPTIONS'
                && $this->request->getHeader('Access-Control-Request-Method') !== null
                ? $this->router->dispatchPreflight() : $this->router->dispatch();
            echo $content;
        } catch (\Throwable $e) {
            $content = $this->handleException($e);
            echo $content;
        }
    }

    private function registerGlobalMiddleware()
    {
        if ($this->enabled('CORS_ENABLED')) {
            $origins = array_values(array_filter(array_map('trim', explode(',', $_ENV['CORS_ORIGINS'] ?? ''))));
            if (!$origins) {
                throw new \RuntimeException('CORS_ORIGINS must be configured when CORS is enabled.');
            }
            $methods = array_values(array_filter(array_map('trim', explode(',', $_ENV['CORS_METHODS'] ?? 'GET,POST,PUT,PATCH,DELETE,OPTIONS'))));
            $headers = array_values(array_filter(array_map('trim', explode(',', $_ENV['CORS_HEADERS'] ?? 'Content-Type,X-CSRF-Token'))));
            $maxAge = filter_var($_ENV['CORS_MAX_AGE'] ?? '600', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (!$methods || $maxAge === false) {
                throw new \RuntimeException('Invalid CORS configuration.');
            }
            $this->container->instance(\Pluto\Middleware\CorsMiddleware::class, new \Pluto\Middleware\CorsMiddleware(
                origins: $origins,
                methods: $methods,
                headers: $headers,
                credentials: $this->enabled('CORS_CREDENTIALS'),
                maxAge: $maxAge
            ));
            $this->router->addGlobalMiddleware(\Pluto\Middleware\CorsMiddleware::class);
        }
        if ($this->enabled('RATE_LIMIT_ENABLED')) {
            $limit = filter_var($_ENV['RATE_LIMIT_REQUESTS'] ?? '60', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $window = filter_var($_ENV['RATE_LIMIT_SECONDS'] ?? '60', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($limit === false || $window === false) {
                throw new \RuntimeException('Invalid rate limit configuration.');
            }
            $this->container->instance(\Pluto\Middleware\RateLimitMiddleware::class, new \Pluto\Middleware\RateLimitMiddleware($limit, $window));
            $this->router->addGlobalMiddleware(\Pluto\Middleware\RateLimitMiddleware::class);
        }
        if ($this->enabled('CSRF_ENABLED')) {
            $this->router->addGlobalMiddleware(\Pluto\Middleware\CsrfMiddleware::class);
        }
        $globalMiddlewarePath = BASE_PATH . '/app/Middleware/GlobalMiddleware.php';
        if (file_exists($globalMiddlewarePath)) {
            $this->router->setGlobalMiddleware(\App\Middleware\GlobalMiddleware::class);
        }
    }

    private function enabled(string $key): bool
    {
        $value = filter_var($_ENV[$key] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($value === null) {
            throw new \RuntimeException("Invalid boolean configuration: {$key}");
        }
        return $value;
    }

    private function registerRoutesFromControllers(string $dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        foreach ($files as $file) {
            if ($file->isDir()) {
                continue;
            }

            if (substr($file->getFilename(), -4) === '.php') {
                $className = str_replace(
                    ['/', '.php'],
                    ['\\', ''],
                    str_replace(BASE_PATH . '/', '', $file->getPathname())
                );

                $className = str_replace('app\\', 'App\\', $className);
                if (class_exists($className)) {
                    $this->router->registerRoutesFromController($className);
                }
            }
        }
    }

    private function systemRoute()
    {
        $routes =
            [
                [
                    'get',
                    '/style/{$style}',
                    ['\Pluto\Template\PlutoUI', 'styles'],
                ],
                [
                    'get',
                    '/script/{$script}',
                    ['\Pluto\Template\PlutoUI', 'scripts'],
                ]
            ];
        foreach ($routes as $route) {
            $this->router->addRoute($route[0], $route[1], $route[2], ['skip' => true]);
        }
        if (filter_var($_ENV['HEALTH_ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->router->addRoute('GET', '/health', fn() => $this->response->apiSuccess(['status' => 'ok']), ['skip' => true]);
            $this->router->addRoute('GET', '/health/ready', function () {
                $checks = array_values(array_filter(array_map('trim', explode(',', $_ENV['HEALTH_CHECKS'] ?? ''))));
                $results = (new Health())->check($checks);
                $ready = !in_array('unavailable', $results, true);
                return $ready
                    ? $this->response->apiSuccess(['status' => 'ok', 'checks' => $results])
                    : $this->response->apiError('Dependencies unavailable', 503, $results);
            }, ['skip' => true]);
        }
    }

    private function logException(\Throwable $e, string $errorId): void
    {
        (new Logger(BASE_PATH . '/storage/logs/app.log'))->log('error', $e->getMessage(), [
            'error_id' => $errorId,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ]);
    }

    public static function uiLog($message): void
    {
        $logDir = BASE_PATH . '/storage/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0777, true);
        }

        $logFile = $logDir . '/ui.log';

        error_log($message, 3, $logFile);
    }


    private function handleException(\Throwable $e): Response|String
    {
        $this->response->setStatusCode(500);

        $isDebug = filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $errorRandomID = uniqid('error_');
        $this->logException($e, $errorRandomID);

        if ($isDebug) {
            if ($this->request->isJson()) {
                return $this->response->apiError($e->getMessage(), 500, [
                    'error_id' => $errorRandomID,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTrace(),
                ]);
            }

            $log = ['file' => BASE_PATH . '/storage/logs/app.log'];
            ob_start();
            require_once BASE_PATH . '/core/Template/errors/500-debug.php';
            $content = ob_get_clean();
            $this->response->setContent($content);
        } else {
            $title = __('errors.500_title');
            $message = __('errors.500_message');

            if ($this->request->isJson()) {
                return $this->response->apiError($message, 500, ['error_id' => $errorRandomID]);
            }

            $bufferLevel = ob_get_level();
            try {
                $this->response->view('errors.500', ['title' => $title, 'message' => $message], 500);
            } catch (\Throwable $renderError) {
                while (ob_get_level() > $bufferLevel) {
                    ob_end_clean();
                }
                $this->logException($renderError, $errorRandomID);
                $this->response->setStatusCode(500);
                $this->response->setContent('<!DOCTYPE html><html><head><meta charset="UTF-8"><title>500</title></head><body><h1>500</h1><p>System error</p></body></html>');
            }
        }

        return $this->response;
    }

    public static function except($e)
    {
        throw new \Exception($e);
        exit();
    }
}
