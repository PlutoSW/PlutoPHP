<?php
namespace Pluto\Queue;

final class Worker
{
    public function __construct(private Queue $queue, private int $visibilityTimeout = 60, private int $retryDelay = 0)
    {
        if ($visibilityTimeout < 1 || $retryDelay < 0) throw new \InvalidArgumentException('Invalid worker timing');
    }

    /** Process at most one job. Returns false if no job was available. */
    public function runOnce(): bool
    {
        $job = $this->queue->reserve($this->visibilityTimeout);
        if ($job === null) return false;
        try {
            $class = $job['job'];
            if (!is_subclass_of($class, Job::class)) throw new \RuntimeException('Job class is unavailable or invalid');
            (new $class())->handle($job['payload']);
        } catch (\Throwable $e) {
            if (!$this->queue->fail($job['id'], $job['token'], get_class($e) . ': ' . $e->getMessage(), $this->retryDelay)) throw new \RuntimeException('Job failed after its reservation was lost', 0, $e);
            return true;
        }
        if (!$this->queue->complete($job['id'], $job['token'])) throw new \RuntimeException('Job completed after its reservation was lost');
        return true;
    }

    public function work(int $sleepSeconds = 1): void
    {
        if ($sleepSeconds < 1) throw new \InvalidArgumentException('Sleep must be positive');
        while (true) if (!$this->runOnce()) sleep($sleepSeconds);
    }
}
