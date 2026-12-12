<?php
namespace Pluto\Queue;

final class Queue
{
    public function __construct(private Store $store) {}

    public static function fromEnv(): self
    {
        $env = static function (string $key, string $default = ''): string {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
            return $value === false || $value === null ? $default : (string) $value;
        };
        $driver = strtolower($env('QUEUE_DRIVER', 'file'));
        $name = $env('QUEUE_NAME', 'default');
        if ($name === '' || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $name)) throw new \InvalidArgumentException('Invalid QUEUE_NAME');
        if ($driver === 'file') {
            $path = $env('QUEUE_FILE', (defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 2)) . '/storage/queue/' . $name . '.json');
            if ($path === '') throw new \InvalidArgumentException('QUEUE_FILE cannot be empty');
            return new self(new FileStore($path));
        }
        if ($driver === 'mysql') {
            if (!extension_loaded('pdo_mysql')) throw new \RuntimeException('Queue mysql driver requires pdo_mysql');
            $host = $env('DB_HOST', '127.0.0.1');
            $database = $env('DB_NAME');
            $user = $env('DB_USERNAME');
            $port = $env('DB_PORT', '3306');
            $charset = $env('DB_CHARSET', 'utf8mb4');
            if ($database === '' || $user === '' || !preg_match('/^[a-zA-Z0-9_.-]+$/', $host) || !ctype_digit($port) || !preg_match('/^[a-zA-Z0-9_]+$/', $charset) || strpbrk($database, ';=') !== false) throw new \InvalidArgumentException('Invalid MySQL queue configuration');
            $pdo = new \PDO("mysql:host=$host;port=$port;dbname=$database;charset=$charset", $user, $env('DB_PASSWORD'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            return new self(new MySQLStore($pdo, $name));
        }
        if ($driver === 'redis') {
            if (!extension_loaded('redis')) throw new \RuntimeException('Queue redis driver requires the phpredis extension');
            $host = $env('REDIS_HOST', '127.0.0.1');
            $port = $env('REDIS_PORT', '6379');
            $db = $env('REDIS_DB', '0');
            if ($host === '' || !ctype_digit($port) || (int)$port < 1 || (int)$port > 65535 || !ctype_digit($db)) throw new \InvalidArgumentException('Invalid Redis queue configuration');
            $redis = new \Redis();
            if (!$redis->connect($host, (int)$port, 2.0)) throw new \RuntimeException('Cannot connect to Redis');
            $password = $env('REDIS_PASSWORD');
            if ($password !== '' && !$redis->auth($password)) throw new \RuntimeException('Redis authentication failed');
            if (!$redis->select((int)$db)) throw new \RuntimeException('Redis database selection failed');
            return new self(new RedisStore($redis, 'pluto:queue:' . $name));
        }
        throw new \InvalidArgumentException("Unsupported queue driver: $driver");
    }

    public function push(string $job, array $payload = [], int $delay = 0, int $maxAttempts = 3, ?string $id = null): string
    {
        if (!is_subclass_of($job, Job::class)) throw new \InvalidArgumentException('Job must implement ' . Job::class);
        if ($delay < 0 || $maxAttempts < 1) throw new \InvalidArgumentException('Invalid delay or max attempts');
        $id ??= bin2hex(random_bytes(16));
        if ($id === '' || strlen($id) > 191) throw new \InvalidArgumentException('Invalid job ID');
        json_encode($payload, JSON_THROW_ON_ERROR);
        $now = time();
        if ($this->store instanceof IndexedStore) {
            $this->store->pushJob(['id' => $id, 'job' => $job, 'payload' => $payload, 'status' => 'pending', 'available_at' => $now + $delay, 'attempts' => 0, 'max_attempts' => $maxAttempts, 'token' => null, 'reserved_until' => null, 'error' => null]);
            return $id;
        }
        return $this->store->update(static function (&$state) use ($job, $payload, $delay, $maxAttempts, $id, $now) {
            if (isset($state['jobs'][$id])) return $id;
            $state['jobs'][$id] = ['id' => $id, 'job' => $job, 'payload' => $payload, 'status' => 'pending', 'available_at' => $now + $delay, 'attempts' => 0, 'max_attempts' => $maxAttempts, 'token' => null, 'reserved_until' => null, 'error' => null];
            return $id;
        });
    }

    public function reserve(int $visibilityTimeout = 60): ?array
    {
        if ($visibilityTimeout < 1) throw new \InvalidArgumentException('Visibility timeout must be positive');
        $now = time();
        $token = bin2hex(random_bytes(16));
        if ($this->store instanceof IndexedStore) return $this->store->reserveJob($now, $visibilityTimeout, $token);
        return $this->store->update(static function (&$state) use ($now, $token, $visibilityTimeout) {
            foreach ($state['jobs'] ?? [] as $id => $job) {
                if ($job['status'] === 'reserved' && $job['reserved_until'] <= $now) {
                    $job['status'] = $job['attempts'] >= $job['max_attempts'] ? 'failed' : 'pending';
                    $job['error'] = 'Reservation expired';
                    $job['token'] = null;
                    $job['reserved_until'] = null;
                    $state['jobs'][$id] = $job;
                }
                if ($job['status'] !== 'pending' || $job['available_at'] > $now) continue;
                $job['status'] = 'reserved';
                $job['attempts']++;
                $job['token'] = $token;
                $job['reserved_until'] = $now + $visibilityTimeout;
                $state['jobs'][$id] = $job;
                return $job;
            }
            return null;
        });
    }

    public function complete(string $id, string $token): bool
    {
        return $this->finish($id, $token, null, 0);
    }

    public function fail(string $id, string $token, string $error, int $retryDelay = 0): bool
    {
        if ($retryDelay < 0) throw new \InvalidArgumentException('Retry delay cannot be negative');
        return $this->finish($id, $token, $error, $retryDelay);
    }

    private function finish(string $id, string $token, ?string $error, int $delay): bool
    {
        $now = time();
        if ($this->store instanceof IndexedStore) return $this->store->finishJob($id, $token, $error === null ? null : substr($error, 0, 4000), $delay, $now);
        return $this->store->update(static function (&$state) use ($id, $token, $error, $delay, $now) {
            $job = $state['jobs'][$id] ?? null;
            if (!$job || $job['status'] !== 'reserved' || !hash_equals($job['token'], $token) || $job['reserved_until'] <= $now) return false;
            $job['status'] = $error === null ? 'completed' : ($job['attempts'] >= $job['max_attempts'] ? 'failed' : 'pending');
            $job['error'] = $error === null ? null : substr($error, 0, 4000);
            $job['available_at'] = $now + $delay;
            $job['token'] = null;
            $job['reserved_until'] = null;
            $state['jobs'][$id] = $job;
            return true;
        });
    }

    public function get(string $id): ?array
    {
        if ($this->store instanceof IndexedStore) return $this->store->getJob($id);
        return $this->store->update(static function (&$state) use ($id) {
            $job = $state['jobs'][$id] ?? null;
            if ($job !== null) unset($job['token']);
            return $job;
        });
    }

    /** Delete up to $limit completed/failed jobs finished strictly before the Unix timestamp. */
    public function prune(int $before, int $limit = 1000): int
    {
        if ($before < 0 || $limit < 1) throw new \InvalidArgumentException('Invalid prune arguments');
        if (!$this->store instanceof IndexedStore) throw new \RuntimeException('Pruning is only supported by indexed queue stores');
        return $this->store->pruneJobs($before, $limit);
    }
}
