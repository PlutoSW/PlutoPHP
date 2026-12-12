<?php
namespace Pluto\Queue;

interface IndexedStore extends Store
{
    public function pushJob(array $job): void;
    public function reserveJob(int $now, int $timeout, string $token): ?array;
    public function finishJob(string $id, string $token, ?string $error, int $delay, int $now): bool;
    public function getJob(string $id): ?array;
    public function pruneJobs(int $before, int $limit): int;
}
