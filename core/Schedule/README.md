# Scheduling

Register tasks on `Schedule` and call `runDue()` every minute. Existing `everyMinute`, `hourly` (minute 00), and `daily` (`at` as `HH:MM`) frequencies remain supported:

```php
$schedule = new \Pluto\Schedule\Schedule($queue, new DateTimeZone('UTC'));
$schedule->add('report', ReportJob::class, frequency: 'daily', at: '09:30');
$schedule->add('cleanup', CleanupJob::class, frequency: '*/15 9-17 * * 1-5');
$schedule->runDue();
```

Five numeric cron fields are minute, hour, day of month, month, day of week. They support `*`, numbers, inclusive ranges, comma-separated lists, and steps on wildcards or ranges. Sunday is 0 or 7. Names, macros, wrapping ranges, seconds, and special cron syntax are not supported. When both day fields start with a non-wildcard, either day may match; otherwise both must match. Steps start at the wildcard's minimum or the range's start.

Timezone defaults to UTC. Matching uses the actual instant converted to the configured timezone: nonexistent daylight-saving minutes do not run, while repeated local minutes are distinct instants and can run twice. Job IDs derive from task name and absolute minute. Repeated/concurrent calls deduplicate only while the queue store retains those IDs and tasks use the same shared store. `runDue()` returns the number of matching enqueue **attempts**, including already-existing IDs, not the number of newly created jobs. Queue failures propagate; later calls can retry.

`runDue()` examines only the supplied/current minute; it does not persist a last-run cursor or automatically catch up after downtime. To explicitly replay missed time, call `runBetween($from, $through)` with `DateTimeImmutable` instants. It considers both endpoint minutes inclusively, in chronological order, and limits each call to 1,440 minutes. Persist and coordinate replay bounds externally; retries can safely overlap while queue IDs are retained. The return value also counts matching attempts, including duplicates. Replay evaluates the current task definitions, not historical ones.

Run `php tests/schedule_tests.php` for self-contained checks.
