# Queue, scheduler and mail

Requires PHP 8.1+ and `core/bootstrap.php` (which loads `.env` and autoloads `Pluto\`). No Composer packages are required. Configuration: `QUEUE_DRIVER=file` (default), `mysql`, or `redis`; `QUEUE_NAME=default`. File storage defaults to `storage/queue/<name>.json`; override with `QUEUE_FILE`. Store this directory outside the web root or deny HTTP access. It must be writable and support reliable `flock` and atomic rename, shared by all workers.

MySQL uses `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET`; it requires PDO MySQL, InnoDB, and MySQL 8.0+ (`SKIP LOCKED`). Create the indexed table explicitly once using a dedicated PDO connection: `(new \Pluto\Queue\MySQLStore($pdo))->install();`. Redis requires phpredis, Redis 7+, `REDIS_HOST`, `REDIS_PORT`, `REDIS_DB`, optionally `REDIS_PASSWORD`, and a Redis instance with persistent storage. Do not configure eviction of queue keys. Missing drivers, configuration and connection errors are exceptions; there is no silent fallback.

```php
require 'core/bootstrap.php';
class ExampleJob implements \Pluto\Queue\Job {
    public function handle(array $payload): void { /* perform idempotent work */ }
}
$queue = \Pluto\Queue\Queue::fromEnv();
$id = $queue->push(ExampleJob::class, ['user_id' => 42], delay: 0, maxAttempts: 3);
$worker = new \Pluto\Queue\Worker($queue, visibilityTimeout: 300, retryDelay: 10);
$worker->runOnce(); // or $worker->work() in a separately supervised CLI process
$status = $queue->get($id);
```

Jobs must be autoloadable, implement `Job`, and have a public zero-argument constructor. Payloads must be JSON-encodable and must not contain secrets. `push` accepts an optional stable `id` for deduplication; an existing ID is never overwritten, even if completed or failed. Failures are retained and retried up to `maxAttempts`. Crashes and expired leases count as attempts. Workers use at-least-once delivery: choose a visibility timeout longer than the worst execution time and make effects idempotent. A stale or expired worker cannot acknowledge a job. Keep producer, worker and Redis server clocks synchronized. MySQL and Redis store individual jobs with indexed ready and lease sets; reservation order is not guaranteed. Each reservation recovers at most 100 expired leases, so a call can return no job while further expired leases await recovery. File storage remains a whole-state implementation intended for small queues. Do not modify the backing data manually while workers run.

Completed and failed jobs are retained until explicitly pruned. On MySQL and Redis, `$queue->prune(time() - 86400, 1000)` deletes at most 1000 terminal jobs finished strictly before the timestamp and returns the count; repeat as needed. Pruning releases their IDs for reuse, including scheduler deduplication IDs. Pending and reserved jobs are never pruned. File stores and custom whole-state stores do not support pruning. The indexed stores no longer support their old `update()` whole-state callback; the `Queue` API and file/custom `Store` callbacks remain supported.

## Upgrading existing MySQL or Redis queues

Back up the legacy state and **stop all old and new producers, schedulers and workers** before upgrading. Indexed stores reject an existing legacy state rather than silently ignoring it. Use a dedicated connection to the same database/Redis DB and queue name:

```php
// MySQL: creates the new table if necessary, requiring CREATE TABLE privilege.
$count = \Pluto\Queue\MySQLStore::migrateLegacy($pdo, 'default');
// OR Redis: use the exact legacy key, e.g. for QUEUE_NAME=default:
$count = \Pluto\Queue\RedisStore::migrateLegacy($redis, 'pluto:queue:default');
```

Migration requires an empty indexed destination, preserves IDs, payloads, attempts, errors and leases, and removes the old state only on success. Terminal records get the migration time as their pruning timestamp. MySQL migration uses a transaction; Redis migration uses one atomic script and can block Redis for a large legacy state. Redis scripts do not roll back writes after runtime errors: on failure, keep processes stopped and restore the backup and empty destination before retrying. Take a backup even though migration checks the source, and verify counts before restarting only the new code. Do not run legacy processes after migration; they would recreate the old state. Outstanding leases can expire during the offline window and will be reclaimed as usual.

## Tests

Run `php core/Queue/tests.php` and `php tests/queue-integration.php`. Integration tests skip unless configured; they never start services. Set `QUEUE_TEST_MYSQL_DSN` (e.g. `mysql:host=127.0.0.1;dbname=queue_test;charset=utf8mb4`), `QUEUE_TEST_MYSQL_USER`, `QUEUE_TEST_MYSQL_PASSWORD` and/or `QUEUE_TEST_REDIS_HOST`, with optional `QUEUE_TEST_REDIS_PORT`, `QUEUE_TEST_REDIS_DB`, `QUEUE_TEST_REDIS_PASSWORD`. Use dedicated test services/databases: tests create MySQL tables and temporary queue data and require permission to delete their own records.

```php
$schedule = new \Pluto\Schedule\Schedule($queue, new DateTimeZone('UTC'));
$schedule->add('daily-report', ExampleJob::class, ['user_id' => 42], 'daily', '09:00');
$schedule->runDue(); // invoke from a system scheduler every minute
```

Frequencies include `everyMinute`, `hourly`, `daily`, and five-field cron expressions. See [scheduling](../Schedule/README.md) for replay, time zones, and deduplication semantics. The scheduler only enqueues; run workers independently.

See [mail](../Mail/README.md) for PHP mail and SMTP options. Queue a job around sending for background delivery.
