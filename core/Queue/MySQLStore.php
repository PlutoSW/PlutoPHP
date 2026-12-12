<?php
namespace Pluto\Queue;

final class MySQLStore implements IndexedStore
{
    public function __construct(private \PDO $pdo, private string $name = 'default')
    {
        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') throw new \InvalidArgumentException('MySQL PDO connection required');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $exists = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pluto_queue_state'")->fetchColumn();
        if ($exists) {
            $query = $pdo->prepare('SELECT 1 FROM pluto_queue_state WHERE name = ?');
            $query->execute([$name]);
            if ($query->fetchColumn()) throw new \RuntimeException('Legacy queue state exists; migrate it offline before using the indexed store');
        }
    }

    public function install(): void
    {
        self::installTable($this->pdo);
    }

    private static function installTable(\PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS pluto_queue_jobs (
            seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            queue_name VARBINARY(191) NOT NULL, job_id VARBINARY(191) NOT NULL,
            job TEXT NOT NULL, payload LONGTEXT NOT NULL,
            status VARCHAR(16) NOT NULL, available_at BIGINT NOT NULL,
            attempts BIGINT NOT NULL, max_attempts BIGINT NOT NULL,
            token VARCHAR(32) NULL, reserved_until BIGINT NULL,
            error BLOB NULL, finished_at BIGINT NULL,
            UNIQUE KEY queue_job (queue_name, job_id),
            KEY ready (queue_name, status, available_at, seq),
            KEY leases (queue_name, status, reserved_until, seq),
            KEY finished (queue_name, finished_at, seq)
        ) ENGINE=InnoDB");
    }

    /** Stop all old and new queue processes before calling this method. */
    public static function migrateLegacy(\PDO $pdo, string $name = 'default'): int
    {
        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') throw new \InvalidArgumentException('MySQL PDO connection required');
        if ($pdo->inTransaction()) throw new \RuntimeException('Migration requires a dedicated connection outside a transaction');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        self::installTable($pdo);
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare('SELECT state FROM pluto_queue_state WHERE name = ? FOR UPDATE');
            $query->execute([$name]);
            $raw = $query->fetchColumn();
            if ($raw === false) throw new \RuntimeException('Legacy queue state not found');
            $jobs = LegacyState::jobs($raw);
            $query = $pdo->prepare('SELECT COUNT(*) FROM pluto_queue_jobs WHERE queue_name = ?');
            $query->execute([$name]);
            if ((int)$query->fetchColumn() !== 0) throw new \RuntimeException('Indexed destination must be empty');
            $insert = $pdo->prepare('INSERT INTO pluto_queue_jobs (queue_name, job_id, job, payload, status, available_at, attempts, max_attempts, token, reserved_until, error, finished_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $now = time();
            foreach ($jobs as $job) {
                $insert->execute([$name, $job['id'], $job['job'], json_encode($job['payload'], JSON_THROW_ON_ERROR), $job['status'], $job['available_at'], $job['attempts'], $job['max_attempts'], $job['token'], $job['reserved_until'], $job['error'], in_array($job['status'], ['completed', 'failed'], true) ? $now : null]);
            }
            $pdo->prepare('DELETE FROM pluto_queue_state WHERE name = ?')->execute([$name]);
            $pdo->commit();
            return count($jobs);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function update(callable $callback): mixed
    {
        throw new \LogicException('Whole-state updates are not supported by the indexed MySQL store');
    }

    public function pushJob(array $job): void
    {
        $this->requireDedicatedConnection();
        $sql = 'INSERT INTO pluto_queue_jobs (queue_name, job_id, job, payload, status, available_at, attempts, max_attempts) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE job_id = job_id';
        $this->pdo->prepare($sql)->execute([$this->name, $job['id'], $job['job'], json_encode($job['payload'], JSON_THROW_ON_ERROR), 'pending', $job['available_at'], 0, $job['max_attempts']]);
    }

    public function reserveJob(int $now, int $timeout, string $token): ?array
    {
        $this->requireDedicatedConnection();
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->pdo->beginTransaction();
        try {
            // Limit recovery work per call, so a backlog of expired leases cannot monopolize a worker.
            for ($i = 0; $i < 100; $i++) {
                $query = $this->pdo->prepare("SELECT * FROM pluto_queue_jobs WHERE queue_name = ? AND status = 'reserved' AND reserved_until <= ? ORDER BY reserved_until, seq LIMIT 1 FOR UPDATE SKIP LOCKED");
                $query->execute([$this->name, $now]);
                $row = $query->fetch(\PDO::FETCH_ASSOC);
                if (!$row) break;
                $status = (int)$row['attempts'] >= (int)$row['max_attempts'] ? 'failed' : 'pending';
                $this->pdo->prepare('UPDATE pluto_queue_jobs SET status = ?, token = NULL, reserved_until = NULL, error = ?, finished_at = ? WHERE seq = ?')
                    ->execute([$status, 'Reservation expired', $status === 'failed' ? $now : null, $row['seq']]);
                if ($status === 'pending') break;
            }
            $query = $this->pdo->prepare("SELECT * FROM pluto_queue_jobs WHERE queue_name = ? AND status = 'pending' AND available_at <= ? ORDER BY available_at, seq LIMIT 1 FOR UPDATE SKIP LOCKED");
            $query->execute([$this->name, $now]);
            $row = $query->fetch(\PDO::FETCH_ASSOC);
            if ($row) {
                $now = time();
                $this->pdo->prepare("UPDATE pluto_queue_jobs SET status = 'reserved', attempts = attempts + 1, token = ?, reserved_until = ?, finished_at = NULL WHERE seq = ?")
                    ->execute([$token, $now + $timeout, $row['seq']]);
                $row['status'] = 'reserved';
                $row['attempts']++;
                $row['token'] = $token;
                $row['reserved_until'] = $now + $timeout;
            }
            $this->pdo->commit();
            return $row ? $this->format($row, true) : null;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function finishJob(string $id, string $token, ?string $error, int $delay, int $now): bool
    {
        $this->requireDedicatedConnection();
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare('SELECT seq, status, token, reserved_until, attempts, max_attempts FROM pluto_queue_jobs WHERE queue_name = ? AND job_id = ? FOR UPDATE');
            $query->execute([$this->name, $id]);
            $row = $query->fetch(\PDO::FETCH_ASSOC);
            $now = time();
            if (!$row || $row['status'] !== 'reserved' || !hash_equals($row['token'], $token) || (int)$row['reserved_until'] <= $now) {
                $this->pdo->commit();
                return false;
            }
            $status = $error === null ? 'completed' : ((int)$row['attempts'] >= (int)$row['max_attempts'] ? 'failed' : 'pending');
            $this->pdo->prepare('UPDATE pluto_queue_jobs SET status = ?, error = ?, available_at = ?, token = NULL, reserved_until = NULL, finished_at = ? WHERE seq = ?')
                ->execute([$status, $error, $now + $delay, $status === 'pending' ? null : $now, $row['seq']]);
            $this->pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function getJob(string $id): ?array
    {
        $this->requireDedicatedConnection();
        $query = $this->pdo->prepare('SELECT * FROM pluto_queue_jobs WHERE queue_name = ? AND job_id = ?');
        $query->execute([$this->name, $id]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        return $row ? $this->format($row, false) : null;
    }

    public function pruneJobs(int $before, int $limit): int
    {
        $this->requireDedicatedConnection();
        $query = $this->pdo->prepare("DELETE FROM pluto_queue_jobs WHERE queue_name = ? AND status IN ('completed', 'failed') AND finished_at < ? ORDER BY finished_at, seq LIMIT " . $limit);
        $query->execute([$this->name, $before]);
        return $query->rowCount();
    }

    private function requireDedicatedConnection(): void
    {
        if ($this->pdo->inTransaction()) throw new \RuntimeException('Queue requires a dedicated connection outside a transaction');
    }

    private function format(array $row, bool $includeToken): array
    {
        $job = ['id' => $row['job_id'], 'job' => $row['job'], 'payload' => json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR),
            'status' => $row['status'], 'available_at' => (int)$row['available_at'], 'attempts' => (int)$row['attempts'],
            'max_attempts' => (int)$row['max_attempts']];
        if ($includeToken) $job['token'] = $row['token'];
        $job['reserved_until'] = $row['reserved_until'] === null ? null : (int)$row['reserved_until'];
        $job['error'] = $row['error'];
        return $job;
    }
}
