<?php
// Optional: configure QUEUE_TEST_MYSQL_DSN or QUEUE_TEST_REDIS_HOST, then run this file.
require dirname(__DIR__) . '/core/bootstrap.php';

use Pluto\Queue\Job;
use Pluto\Queue\MySQLStore;
use Pluto\Queue\Queue;
use Pluto\Queue\RedisStore;

final class IntegrationQueueJob implements Job
{
    public function handle(array $payload): void {}
}
function insist(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function connection(string $backend, string $name): array
{
    if ($backend === 'mysql') {
        $pdo = new PDO(getenv('QUEUE_TEST_MYSQL_DSN'), getenv('QUEUE_TEST_MYSQL_USER') ?: '', getenv('QUEUE_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $store = new MySQLStore($pdo, $name);
        $store->install();
        return [$store, $pdo];
    }
    $redis = new Redis();
    if (!$redis->connect(getenv('QUEUE_TEST_REDIS_HOST'), (int)(getenv('QUEUE_TEST_REDIS_PORT') ?: 6379), 2)) throw new RuntimeException('Redis connection failed');
    if (getenv('QUEUE_TEST_REDIS_PASSWORD') && !$redis->auth(getenv('QUEUE_TEST_REDIS_PASSWORD'))) throw new RuntimeException('Redis authentication failed');
    if (!$redis->select((int)(getenv('QUEUE_TEST_REDIS_DB') ?: 0))) throw new RuntimeException('Redis selection failed');
    return [new RedisStore($redis, 'pluto:queue:' . $name), $redis];
}
if (in_array($argv[1] ?? '', ['reserve', 'push'], true)) {
    [$store] = connection($argv[2], $argv[3]);
    $queue = new Queue($store);
    if ($argv[1] === 'push') {
        $queue->push(IntegrationQueueJob::class, ['worker' => $argv[4]], id: 'raced');
        echo 'pushed';
    } else {
        $job = $queue->reserve(30);
        echo $job ? 'won' : 'empty';
    }
    exit;
}
$backends = [];
if (getenv('QUEUE_TEST_MYSQL_DSN')) $backends[] = 'mysql';
if (getenv('QUEUE_TEST_REDIS_HOST')) $backends[] = 'redis';
if (!$backends) {
    echo "Queue integration skipped: no services configured\n";
    exit;
}
foreach ($backends as $backend) {
    if ($backend === 'redis' && !extension_loaded('redis')) throw new RuntimeException('Redis integration configured but phpredis is unavailable');
    $name = 'integration-' . bin2hex(random_bytes(8));
    [$store, $client] = connection($backend, $name);
    $queue = new Queue($store);
    $ids = ['dedup', 'lease', 'expired', 'parallel', 'delayed', 'legacy', 'raced', 'retry'];
    try {
        $legacy = ['jobs' => ['legacy' => ['id' => 'legacy', 'job' => IntegrationQueueJob::class, 'payload' => ['old' => true],
            'status' => 'reserved', 'available_at' => time() - 10, 'attempts' => 1, 'max_attempts' => 2,
            'token' => 'legacy-token', 'reserved_until' => time() + 30, 'error' => null]]];
        $raw = json_encode($legacy, JSON_THROW_ON_ERROR);
        if ($backend === 'mysql') {
            $client->exec('CREATE TABLE IF NOT EXISTS pluto_queue_state (name VARCHAR(191) PRIMARY KEY, state LONGTEXT NOT NULL) ENGINE=InnoDB');
            $client->prepare('INSERT INTO pluto_queue_state (name, state) VALUES (?, ?)')->execute([$name, $raw]);
        } else {
            $client->set('pluto:queue:' . $name, $raw);
        }
        try {
            connection($backend, $name);
            throw new RuntimeException("$backend: legacy state was not rejected");
        } catch (RuntimeException $e) {
            insist(str_contains($e->getMessage(), 'Legacy queue state exists'), "$backend: wrong legacy guard error");
        }
        $count = $backend === 'mysql' ? MySQLStore::migrateLegacy($client, $name) : RedisStore::migrateLegacy($client, 'pluto:queue:' . $name);
        insist($count === 1, "$backend: migration count");
        [$store] = connection($backend, $name);
        $queue = new Queue($store);
        insist($queue->get('legacy')['payload'] === ['old' => true] && $queue->complete('legacy', 'legacy-token'), "$backend: migration lease");
        insist($queue->prune(time() + 1) === 1, "$backend: migrated terminal prune");
        $queue->push(IntegrationQueueJob::class, ['a' => []], id: 'dedup');
        $queue->push(IntegrationQueueJob::class, ['overwritten' => true], id: 'dedup');
        insist($queue->get('dedup')['payload'] === ['a' => []], "$backend: duplicate payload");
        $job = $queue->reserve(30);
        insist($job['id'] === 'dedup' && !isset($queue->get('dedup')['token']), "$backend: reservation/get");
        insist(!$queue->complete('dedup', 'wrong') && $queue->fail('dedup', $job['token'], '', 60), "$backend: token/retry");
        insist($queue->get('dedup')['error'] === '' && $queue->reserve() === null, "$backend: retry delay");
        $queue->push(IntegrationQueueJob::class, maxAttempts: 2, id: 'retry');
        $job = $queue->reserve();
        insist($queue->fail('retry', $job['token'], 'first'), "$backend: first failure");
        $job = $queue->reserve();
        insist($job['attempts'] === 2 && $queue->fail('retry', $job['token'], 'last') && $queue->get('retry')['status'] === 'failed', "$backend: attempt limit");
        insist($queue->prune(time() + 1) === 1, "$backend: retry prune");

        $queue->push(IntegrationQueueJob::class, maxAttempts: 2, id: 'lease');
        $first = $queue->reserve(1);
        sleep(2);
        insist(!$queue->complete('lease', $first['token']), "$backend: expired ack");
        $second = $queue->reserve(30);
        insist($second['id'] === 'lease' && $second['attempts'] === 2 && !$queue->complete('lease', $first['token']), "$backend: reclaim");
        insist($queue->complete('lease', $second['token']), "$backend: current ack");
        $queue->push(IntegrationQueueJob::class, maxAttempts: 1, id: 'expired');
        $queue->reserve(1);
        sleep(2);
        insist($queue->reserve() === null && $queue->get('expired')['status'] === 'failed', "$backend: expired last attempt");

        $queue->push(IntegrationQueueJob::class, id: 'parallel');
        $processes = [];
        for ($i = 0; $i < 4; $i++) {
            $proc = proc_open([PHP_BINARY, __FILE__, 'reserve', $backend, $name], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) throw new RuntimeException('Could not start test worker');
            fclose($pipes[0]);
            $processes[] = [$proc, $pipes];
        }
        $results = [];
        foreach ($processes as [$proc, $pipes]) {
            $results[] = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            insist(proc_close($proc) === 0, "$backend: worker failed: $err");
        }
        insist(count(array_filter($results, fn($v) => $v === 'won')) === 1 && count(array_filter($results, fn($v) => $v === 'empty')) === 3, "$backend: concurrent reservation");
        $processes = [];
        for ($i = 0; $i < 4; $i++) {
            $proc = proc_open([PHP_BINARY, __FILE__, 'push', $backend, $name, (string)$i], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) throw new RuntimeException('Could not start test producer');
            fclose($pipes[0]);
            $processes[] = [$proc, $pipes];
        }
        foreach ($processes as [$proc, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            insist(proc_close($proc) === 0 && $out === 'pushed', "$backend: producer failed: $err");
        }
        $raced = $queue->reserve(30);
        insist($raced['id'] === 'raced' && isset($raced['payload']['worker']) && $queue->reserve() === null, "$backend: concurrent deduplication");
        $queue->push(IntegrationQueueJob::class, delay: 600, id: 'delayed');
        insist($queue->prune(0) === 0, "$backend: prune cutoff");
        insist($queue->prune(time() + 1, 1) === 1, "$backend: bounded prune");
        insist($queue->prune(time() + 1, 10) === 1, "$backend: terminal prune");
        insist($queue->get('parallel')['status'] === 'reserved' && $queue->get('delayed')['status'] === 'pending' && $queue->get('dedup')['status'] === 'pending', "$backend: prune active jobs");
        $queue->push(IntegrationQueueJob::class, ['new' => true], id: 'lease');
        insist($queue->get('lease')['payload'] === ['new' => true], "$backend: prune releases deduplication");
        echo "$backend integration passed\n";
    } finally {
        if ($backend === 'mysql') {
            $client->prepare('DELETE FROM pluto_queue_jobs WHERE queue_name = ?')->execute([$name]);
            $client->prepare('DELETE FROM pluto_queue_state WHERE name = ?')->execute([$name]);
        } else {
            $prefix = 'pluto:queue:{' . hash('sha256', 'pluto:queue:' . $name) . '}:';
            $keys = [$prefix . 'ready', $prefix . 'leases', $prefix . 'finished', 'pluto:queue:' . $name];
            foreach ($ids as $id) $keys[] = $prefix . 'j:' . hash('sha256', $id);
            $client->del($keys);
        }
    }
}
