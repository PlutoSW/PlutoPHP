<?php

namespace Pluto;

use PDO;
use RuntimeException;
use Throwable;

class Health
{
    public function __construct(private ?Logger $logger = null) {}

    public function check(array $checks): array
    {
        $results = ['application' => 'ok'];
        foreach (array_unique($checks) as $check) {
            if (!in_array($check, ['mysql', 'redis'], true)) {
                throw new \InvalidArgumentException("Unknown health check: {$check}");
            }
            try {
                if ($check === 'mysql') {
                    $host = $_ENV['DB_HOST'] ?? '127.0.0.1';
                    $database = $_ENV['DB_NAME'] ?? '';
                    $port = $_ENV['DB_PORT'] ?? '3306';
                    if ($database === '' || strpbrk($host . $database . $port, ';=') !== false || !ctype_digit((string) $port)) {
                        throw new RuntimeException('Invalid database configuration');
                    }
                    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database}", $_ENV['DB_USERNAME'] ?? '', $_ENV['DB_PASSWORD'] ?? '', [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_TIMEOUT => 2,
                    ]);
                    $pdo->query('SELECT 1');
                } else {
                    if (!extension_loaded('redis')) {
                        throw new RuntimeException('Redis extension is not installed');
                    }
                    $redis = new \Redis();
                    if (!$redis->connect($_ENV['REDIS_HOST'] ?? '127.0.0.1', (int) ($_ENV['REDIS_PORT'] ?? 6379), 2.0)) {
                        throw new RuntimeException('Redis connection failed');
                    }
                    if (!empty($_ENV['REDIS_PASSWORD']) && !$redis->auth($_ENV['REDIS_PASSWORD'])) {
                        throw new RuntimeException('Redis authentication failed');
                    }
                    if (!$redis->select((int) ($_ENV['REDIS_DB'] ?? 0)) || !$redis->ping()) {
                        throw new RuntimeException('Redis health check failed');
                    }
                    $redis->close();
                }
                $results[$check] = 'ok';
            } catch (Throwable $e) {
                ($this->logger ?? new Logger(BASE_PATH . '/storage/logs/app.log'))->log(
                    'error',
                    "Health check {$check} failed: " . $e->getMessage(),
                    ['check' => $check]
                );
                $results[$check] = 'unavailable';
            }
        }
        return $results;
    }
}
