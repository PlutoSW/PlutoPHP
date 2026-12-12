<?php

namespace Pluto\Middleware;

use Closure;
use Pluto\Csrf;
use Pluto\Middleware;
use Pluto\Request;
use Pluto\Response;

class CsrfMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next)
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }
        $headers = array_change_key_case($request->getHeaders(), CASE_LOWER);
        $token = $headers['x-csrf-token'] ?? $_POST['_token'] ?? null;
        if ($token === null) {
            $payload = $request->payload();
            $token = is_array($payload) ? ($payload['_token'] ?? null) : null;
        }
        if (!Csrf::verify($token)) {
            return Response::getInstance()->apiError('CSRF token mismatch.', 403);
        }
        return $next($request);
    }
}
