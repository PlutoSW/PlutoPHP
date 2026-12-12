<?php

require dirname(__DIR__) . '/core/bootstrap.php';

use Pluto\Queue\FileStore;
use Pluto\Queue\Job;
use Pluto\Queue\Queue;
use Pluto\Request;
use Pluto\Response;
use Pluto\Router;
use Pluto\Validation;

final class BenchmarkQueueJob implements Job
{
    public function handle(array $payload): void {}
}

$iterations = isset($argv[1]) ? filter_var($argv[1], FILTER_VALIDATE_INT) : 200;
if ($iterations === false || $iterations < 1 || $iterations > 10000) {
    fwrite(STDERR, "Usage: php tests/benchmark.php [iterations: 1..10000]\n");
    exit(2);
}

$measure = static function (string $name, callable $work, int $count): void {
    $start = hrtime(true);
    $work();
    $elapsed = hrtime(true) - $start;
    printf("%-12s %8d iterations %10.3f ms total %10.3f us/op\n", $name, $count, $elapsed / 1e6, $elapsed / $count / 1e3);
};

$request = new Request();
$router = new Router($request, new Response());
$router->addRoute('GET', '/bench/{<int>$id}', static fn (string $id): string => $id);
$measure('routing', static function () use ($iterations, $router): void {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    for ($i = 0; $i < $iterations; $i++) {
        $_SERVER['REQUEST_URI'] = '/bench/' . $i;
        $router->dispatch();
    }
}, $iterations);

$measure('validation', static function () use ($iterations): void {
    for ($i = 0; $i < $iterations; $i++) {
        $validation = new Validation(['email' => "user$i@example.com", 'age' => 25], [
            'email' => 'required|email',
            'age' => 'integer|min:18',
        ]);
        if (!$validation->passes()) throw new RuntimeException('Benchmark validation unexpectedly failed');
    }
}, $iterations);

$runtime = sys_get_temp_dir() . '/pluto-benchmark-' . bin2hex(random_bytes(12));
if (!mkdir($runtime, 0700)) throw new RuntimeException('Cannot create benchmark directory');
$queuePath = $runtime . '/jobs.json';
$queue = new Queue(new FileStore($queuePath));
try {
    $measure('queue', static function () use ($iterations, $queue): void {
        for ($i = 0; $i < $iterations; $i++) {
            $id = $queue->push(BenchmarkQueueJob::class, ['n' => $i], id: 'bench-' . $i);
            $reserved = $queue->reserve();
            if ($reserved === null || $reserved['id'] !== $id || !$queue->complete($id, $reserved['token'])) {
                throw new RuntimeException('Benchmark queue cycle failed');
            }
        }
    }, $iterations);
} finally {
    if (is_file($queuePath)) unlink($queuePath);
    if (is_file($queuePath . '.lock')) unlink($queuePath . '.lock');
    rmdir($runtime);
}

printf("PHP %s; queue=filesystem; iterations=%d\n", PHP_VERSION, $iterations);
