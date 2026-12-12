<?php

namespace Pluto\Middleware;

use Closure;
use InvalidArgumentException;
use Pluto\Middleware;
use Pluto\Request;
use Pluto\Response;
use RuntimeException;

/**
 * Fixed-window, per-remote-address limiter using locked local files.
 * The directory must be shared by workers and inaccessible from the web.
 * Configure via constructor or a no-argument subclass for Router registration.
 */
class RateLimitMiddleware implements Middleware
{
    private string $directory;

    public function __construct(private int $limit = 60, private int $seconds = 60, ?string $directory = null)
    {
        if ($limit < 1 || $seconds < 1) {
            throw new InvalidArgumentException('Rate limit and window must be positive.');
        }
        $this->directory = $directory ?? dirname(__DIR__, 2) . '/storage/rate-limits';
    }

    public function handle(Request $request, Closure $next)
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException('Cannot rate-limit a request without a valid remote address.');
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Cannot create rate-limit directory.');
        }
        $file = @fopen($this->directory . '/' . hash('sha256', $ip) . '.json', 'c+');
        if ($file === false) {
            throw new RuntimeException('Cannot open rate-limit state.');
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw new RuntimeException('Cannot lock rate-limit state.');
            }
            $raw = stream_get_contents($file);
            $state = $raw === '' ? null : json_decode($raw, true);
            if ($raw === false || ($raw !== '' && (!is_array($state) || !isset($state['start'], $state['count']) || !is_int($state['start']) || !is_int($state['count']) || $state['count'] < 0))) {
                throw new RuntimeException('Invalid rate-limit state.');
            }
            $now = time();
            if ($state === null || $now < $state['start'] || $now - $state['start'] >= $this->seconds) {
                $state = ['start' => $now, 'count' => 0];
            }
            $allowed = $state['count'] < $this->limit;
            if ($allowed) {
                $state['count']++;
            }
            $encoded = json_encode($state);
            rewind($file);
            if (!ftruncate($file, 0) || fwrite($file, $encoded) !== strlen($encoded) || !fflush($file)) {
                throw new RuntimeException('Cannot write rate-limit state.');
            }
            $remaining = max(0, $this->limit - $state['count']);
            $retry = max(1, $state['start'] + $this->seconds - $now);
        } finally {
            fclose($file);
        }
        header('X-RateLimit-Limit: ' . $this->limit);
        header('X-RateLimit-Remaining: ' . $remaining);
        if (!$allowed) {
            header('Retry-After: ' . $retry);
            return Response::getInstance()->apiError('Too many requests.', 429);
        }
        return $next($request);
    }
}
