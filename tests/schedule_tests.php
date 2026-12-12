<?php
require dirname(__DIR__) . '/core/bootstrap.php';
use Pluto\Queue\{Job, Queue, Store};
use Pluto\Schedule\Schedule;
final class MemoryStore implements Store {
    public array $state = ['jobs' => []];
    public function update(callable $callback): mixed { return $callback($this->state); }
}
final class ScheduleJob implements Job { public function handle(array $payload): void {} }
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function dt(string $s): DateTimeImmutable { return new DateTimeImmutable($s); }
$store = new MemoryStore(); $schedule = new Schedule(new Queue($store));
$schedule->add('cron', ScheduleJob::class, frequency: '*/15 9-17 * * 1-5');
check($schedule->runDue(dt('2026-01-05 09:30 UTC')) === 1, 'cron should match');
check($schedule->runDue(dt('2026-01-05 09:31 UTC')) === 0, 'step should not match');
check($schedule->runDue(dt('2026-01-04 09:30 UTC')) === 0, 'weekday should not match');
check($schedule->runDue(dt('2026-01-05 09:30 UTC')) === 1 && count($store->state['jobs']) === 1, 'deduplication and attempt count');
$day = new Schedule(new Queue(new MemoryStore()));
$day->add('day', ScheduleJob::class, frequency: '0 0 1 * 1');
check($day->runDue(dt('2026-06-08 00:00 UTC')) === 1 && $day->runDue(dt('2026-07-01 00:00 UTC')) === 1 && $day->runDue(dt('2026-07-02 00:00 UTC')) === 0, 'day-of-month/day-of-week OR');
$sunday = new Schedule(new Queue(new MemoryStore()));
$sunday->add('sunday', ScheduleJob::class, frequency: '0 0 * * 7');
check($sunday->runDue(dt('2026-01-04 00:00 UTC')) === 1, 'Sunday 7');
$wildcardDay = new Schedule(new Queue(new MemoryStore()));
$wildcardDay->add('wildcard-day', ScheduleJob::class, frequency: '0 0 */2 * 1');
check($wildcardDay->runDue(dt('2026-06-08 00:00 UTC')) === 0 && $wildcardDay->runDue(dt('2026-06-15 00:00 UTC')) === 1, 'stepped wildcard day combines with weekday');
foreach (['* * *', '0 0 0 * *', '*/0 * * * *', '60 * * * *', '1/2 * * * *', '5-2 * * * *'] as $bad) {
    try { (new Schedule(new Queue(new MemoryStore())))->add('bad', ScheduleJob::class, frequency: $bad); throw new RuntimeException('Invalid cron accepted: ' . $bad); } catch (InvalidArgumentException $expected) {}
}
$store = new MemoryStore(); $replay = new Schedule(new Queue($store), new DateTimeZone('America/New_York'));
$replay->add('minute', ScheduleJob::class);
check($replay->runBetween(dt('2026-11-01 05:59:30 UTC'), dt('2026-11-01 06:01:00 UTC')) === 3, 'replay across DST fallback');
check($replay->runBetween(dt('2026-11-01 05:59:00 UTC'), dt('2026-11-01 06:01:59 UTC')) === 3 && count($store->state['jobs']) === 3, 'replay idempotency');
$fall = new Schedule(new Queue(new MemoryStore()), new DateTimeZone('America/New_York'));
$fall->add('daily', ScheduleJob::class, frequency: 'daily', at: '01:30');
check($fall->runDue(dt('2026-11-01 05:30 UTC')) === 1 && $fall->runDue(dt('2026-11-01 06:30 UTC')) === 1, 'repeated local time should run twice');
$spring = new Schedule(new Queue(new MemoryStore()), new DateTimeZone('America/New_York'));
$spring->add('daily', ScheduleJob::class, frequency: 'daily', at: '02:30');
check($spring->runBetween(dt('2026-03-08 06:00 UTC'), dt('2026-03-08 08:00 UTC')) === 0, 'nonexistent local time should not run');
try { $replay->runBetween(dt('2026-01-01 UTC'), dt('2026-01-02 UTC')); throw new RuntimeException('Unbounded replay accepted'); } catch (InvalidArgumentException $expected) {}
echo "Schedule tests passed\n";
