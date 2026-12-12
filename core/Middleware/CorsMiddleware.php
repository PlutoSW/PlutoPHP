<?php

namespace Pluto\Middleware;

use Closure;
use InvalidArgumentException;
use Pluto\Middleware;
use Pluto\Request;
use Pluto\Response;

/** Configure via constructor or a no-argument subclass when registering with Router. */
class CorsMiddleware implements Middleware
{
    public function __construct(
        private array $origins = [],
        private array $methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        private array $headers = ['Content-Type', 'X-CSRF-Token'],
        private bool $credentials = false,
        private int $maxAge = 600
    ) {
        if ($maxAge < 0 || ($credentials && in_array('*', $origins, true))) {
            throw new InvalidArgumentException('Invalid CORS configuration.');
        }
        foreach (array_merge($origins, $methods, $headers) as $value) {
            if (!is_string($value) || $value === '' || preg_match('/[\r\n]/', $value)) {
                throw new InvalidArgumentException('Invalid CORS configuration value.');
            }
        }
    }

    public function handle(Request $request, Closure $next)
    {
        $headers = array_change_key_case($request->getHeaders(), CASE_LOWER);
        $origin = $headers['origin'] ?? null;
        if (!is_string($origin) || $origin === '' || preg_match('/[\r\n]/', $origin)) {
            return $next($request);
        }
        header('Vary: Origin', false);
        $allowed = in_array('*', $this->origins, true) || in_array($origin, $this->origins, true);
        $preflight = $request->getMethod() === 'OPTIONS' && isset($headers['access-control-request-method']);
        if ($preflight) {
            header('Vary: Access-Control-Request-Method', false);
            header('Vary: Access-Control-Request-Headers', false);
            $method = strtoupper(trim($headers['access-control-request-method']));
            $requested = array_filter(array_map('trim', explode(',', $headers['access-control-request-headers'] ?? '')), 'strlen');
            $allowedHeaders = array_map('strtolower', $this->headers);
            if (!$allowed || !in_array($method, array_map('strtoupper', $this->methods), true)
                || array_diff(array_map('strtolower', $requested), $allowedHeaders)) {
                return Response::getInstance()->apiError('CORS preflight denied.', 403);
            }
        }
        if ($allowed) {
            header('Access-Control-Allow-Origin: ' . (in_array('*', $this->origins, true) ? '*' : $origin));
            if ($this->credentials) {
                header('Access-Control-Allow-Credentials: true');
            }
        }
        if ($preflight) {
            header('Access-Control-Allow-Methods: ' . implode(', ', $this->methods));
            header('Access-Control-Allow-Headers: ' . implode(', ', $this->headers));
            header('Access-Control-Max-Age: ' . $this->maxAge);
            $response = Response::getInstance();
            $response->setStatusCode(204);
            return $response->setContent('');
        }
        return $next($request);
    }
}
