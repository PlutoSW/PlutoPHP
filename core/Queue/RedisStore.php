<?php
namespace Pluto\Queue;

final class RedisStore implements IndexedStore
{
    private string $prefix;

    public function __construct(private \Redis $redis, private string $key = 'pluto:queue:default')
    {
        if ($redis->exists($key)) throw new \RuntimeException('Legacy queue state exists; migrate it offline before using the indexed store');
        $this->prefix = 'pluto:queue:{' . hash('sha256', $key) . '}:';
    }

    public function update(callable $callback): mixed
    {
        throw new \LogicException('Whole-state updates are not supported by the indexed Redis store');
    }

    /** Stop all old and new queue processes before calling this method. */
    public static function migrateLegacy(\Redis $redis, string $key = 'pluto:queue:default'): int
    {
        $raw = $redis->get($key);
        if ($raw === false) throw new \RuntimeException('Legacy queue state not found');
        $jobs = LegacyState::jobs($raw);
        $prefix = 'pluto:queue:{' . hash('sha256', $key) . '}:';
        $args = [$key, $prefix . 'ready', $prefix . 'leases', $prefix . 'finished', $raw, $prefix, time(), count($jobs)];
        $seen = [];
        foreach ($jobs as $job) {
            $digest = hash('sha256', $job['id']);
            if (isset($seen[$digest])) throw new \RuntimeException('Duplicate legacy queue job ID');
            $seen[$digest] = true;
            array_push($args, $digest, $job['id'], $job['job'], json_encode($job['payload'], JSON_THROW_ON_ERROR), $job['status'],
                $job['available_at'], $job['attempts'], $job['max_attempts'], $job['token'] ?? '', $job['reserved_until'] ?? '',
                $job['error'] ?? '', $job['error'] === null ? 1 : 0);
        }
        $script = <<<'LUA'
if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
for i = 2, 4 do
    if redis.call('EXISTS', KEYS[i]) ~= 0 then return -1 end
end
local count = tonumber(ARGV[4])
for n = 0, count - 1 do
    local pos = 5 + n * 12
    if redis.call('EXISTS', ARGV[2] .. 'j:' .. ARGV[pos]) ~= 0 then return -1 end
end
for n = 0, count - 1 do
    local pos = 5 + n * 12
    local id = ARGV[pos]
    local k = ARGV[2] .. 'j:' .. id
    local status = ARGV[pos + 4]
    redis.call('HSET', k, 'id', ARGV[pos + 1], 'job', ARGV[pos + 2], 'payload', ARGV[pos + 3], 'status', status,
        'available_at', ARGV[pos + 5], 'attempts', ARGV[pos + 6], 'max_attempts', ARGV[pos + 7], 'token', ARGV[pos + 8],
        'reserved_until', ARGV[pos + 9], 'error', ARGV[pos + 10], 'error_null', ARGV[pos + 11])
    if status == 'pending' then redis.call('ZADD', KEYS[2], ARGV[pos + 5], id)
    elseif status == 'reserved' then redis.call('ZADD', KEYS[3], ARGV[pos + 9], id)
    else redis.call('ZADD', KEYS[4], ARGV[3], id) end
end
redis.call('DEL', KEYS[1])
return 1
LUA;
        $result = $redis->eval($script, $args, 4);
        if ($result !== 1) throw new \RuntimeException('Redis legacy migration failed or destination is not empty');
        return count($jobs);
    }

    private function run(string $operation, array $args): mixed
    {
        $script = <<<'LUA'
local ready, leases, finished = KEYS[1], KEYS[2], KEYS[3]
local prefix, op = ARGV[1], ARGV[2]
local function jobkey(id) return prefix .. 'j:' .. id end
local function snapshot(k)
    return redis.call('HMGET', k, 'id', 'job', 'payload', 'status', 'available_at', 'attempts', 'max_attempts', 'token', 'reserved_until', 'error', 'error_null')
end
if op == 'push' then
    local k = jobkey(ARGV[3])
    if redis.call('EXISTS', k) == 0 then
        redis.call('HSET', k, 'id', ARGV[4], 'job', ARGV[5], 'payload', ARGV[6], 'status', 'pending', 'available_at', ARGV[7], 'attempts', 0, 'max_attempts', ARGV[8], 'token', '', 'reserved_until', '', 'error', '', 'error_null', 1)
        redis.call('ZADD', ready, ARGV[7], ARGV[3])
    end
    return 1
elseif op == 'reserve' then
    local now = tonumber(redis.call('TIME')[1])
    for i = 1, 100 do
        local ids = redis.call('ZRANGEBYSCORE', leases, '-inf', now, 'LIMIT', 0, 1)
        if #ids == 0 then break end
        local id, k = ids[1], jobkey(ids[1])
        redis.call('ZREM', leases, id)
        local attempts = tonumber(redis.call('HGET', k, 'attempts'))
        local maximum = tonumber(redis.call('HGET', k, 'max_attempts'))
        redis.call('HSET', k, 'token', '', 'reserved_until', '', 'error', 'Reservation expired', 'error_null', 0)
        if attempts >= maximum then
            redis.call('HSET', k, 'status', 'failed')
            redis.call('ZADD', finished, now, id)
        else
            redis.call('HSET', k, 'status', 'pending')
            redis.call('ZADD', ready, redis.call('HGET', k, 'available_at'), id)
            break
        end
    end
    local ids = redis.call('ZRANGEBYSCORE', ready, '-inf', now, 'LIMIT', 0, 1)
    if #ids == 0 then return {} end
    local id, k = ids[1], jobkey(ids[1])
    redis.call('ZREM', ready, id)
    redis.call('HINCRBY', k, 'attempts', 1)
    redis.call('HSET', k, 'status', 'reserved', 'token', ARGV[5], 'reserved_until', now + tonumber(ARGV[4]))
    redis.call('ZADD', leases, now + tonumber(ARGV[4]), id)
    return snapshot(k)
elseif op == 'finish' then
    local id, k, now = ARGV[3], jobkey(ARGV[3]), tonumber(redis.call('TIME')[1])
    if redis.call('HGET', k, 'status') ~= 'reserved' or redis.call('HGET', k, 'token') ~= ARGV[4]
        or tonumber(redis.call('HGET', k, 'reserved_until')) <= now then return 0 end
    local status
    if ARGV[6] == '1' then status = 'completed'
    elseif tonumber(redis.call('HGET', k, 'attempts')) >= tonumber(redis.call('HGET', k, 'max_attempts')) then status = 'failed'
    else status = 'pending' end
    local available = now + tonumber(ARGV[8])
    redis.call('HSET', k, 'status', status, 'token', '', 'reserved_until', '', 'error', ARGV[7], 'error_null', ARGV[6], 'available_at', available)
    redis.call('ZREM', leases, id)
    if status == 'pending' then redis.call('ZADD', ready, available, id)
    else redis.call('ZADD', finished, now, id) end
    return 1
elseif op == 'get' then
    local k = jobkey(ARGV[3])
    if redis.call('EXISTS', k) == 0 then return {} end
    return snapshot(k)
elseif op == 'prune' then
    local ids = redis.call('ZRANGEBYSCORE', finished, '-inf', '(' .. ARGV[3], 'LIMIT', 0, tonumber(ARGV[4]))
    for _, id in ipairs(ids) do
        redis.call('DEL', jobkey(id))
        redis.call('ZREM', finished, id)
    end
    return #ids
end
return redis.error_reply('Unknown queue operation')
LUA;
        $result = $this->redis->eval($script, array_merge([$this->prefix . 'ready', $this->prefix . 'leases', $this->prefix . 'finished', $this->prefix, $operation], $args), 3);
        if ($result === false) throw new \RuntimeException('Redis queue operation failed: ' . $this->redis->getLastError());
        return $result;
    }

    public function pushJob(array $job): void
    {
        $this->run('push', [hash('sha256', $job['id']), $job['id'], $job['job'], json_encode($job['payload'], JSON_THROW_ON_ERROR), $job['available_at'], $job['max_attempts']]);
    }

    public function reserveJob(int $now, int $timeout, string $token): ?array
    {
        return $this->format($this->run('reserve', [$now, $timeout, $token]), true);
    }

    public function finishJob(string $id, string $token, ?string $error, int $delay, int $now): bool
    {
        return $this->run('finish', [hash('sha256', $id), $token, $now, $error === null ? 1 : 0, $error ?? '', $delay]) === 1;
    }

    public function getJob(string $id): ?array
    {
        return $this->format($this->run('get', [hash('sha256', $id)]), false);
    }

    public function pruneJobs(int $before, int $limit): int
    {
        return $this->run('prune', [$before, $limit]);
    }

    private function format(array $row, bool $includeToken): ?array
    {
        if (!$row) return null;
        $job = ['id' => $row[0], 'job' => $row[1], 'payload' => json_decode($row[2], true, 512, JSON_THROW_ON_ERROR),
            'status' => $row[3], 'available_at' => (int)$row[4], 'attempts' => (int)$row[5], 'max_attempts' => (int)$row[6]];
        if ($includeToken) $job['token'] = $row[7];
        $job['reserved_until'] = $row[8] === '' ? null : (int)$row[8];
        $job['error'] = $row[10] === '1' ? null : $row[9];
        return $job;
    }
}
