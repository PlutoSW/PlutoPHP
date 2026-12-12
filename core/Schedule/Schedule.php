<?php
namespace Pluto\Schedule;

use Pluto\Queue\Queue;

final class Schedule
{
    private array $tasks = [];

    public function __construct(private Queue $queue, private ?\DateTimeZone $timezone = null) {}

    /** Register a task with a named frequency or a five-field cron expression. */
    public function add(string $name, string $job, array $payload = [], string $frequency = 'everyMinute', string $at = '00:00', int $maxAttempts = 3): self
    {
        if ($name === '' || isset($this->tasks[$name])) throw new \InvalidArgumentException('Task name must be nonempty and unique');
        if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $at) || $maxAttempts < 1) throw new \InvalidArgumentException('Invalid schedule');
        $cron = match ($frequency) {
            'everyMinute' => '* * * * *',
            'hourly' => '0 * * * *',
            'daily' => (int) substr($at, 3, 2) . ' ' . (int) substr($at, 0, 2) . ' * * *',
            default => $frequency,
        };
        $fields = preg_split('/\s+/', trim($cron));
        if (count($fields) !== 5) throw new \InvalidArgumentException('Invalid cron expression');
        $ranges = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];
        $parsed = [];
        foreach ($fields as $i => $field) $parsed[] = self::parseField($field, ...$ranges[$i]);
        $this->tasks[$name] = compact('name', 'job', 'payload', 'maxAttempts', 'parsed', 'fields');
        return $this;
    }

    /** Enqueue tasks due in this minute; the count is matching attempts, including duplicates. */
    public function runDue(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now');
        $local = $now->setTimezone($this->timezone ?? new \DateTimeZone('UTC'));
        $values = [(int) $local->format('i'), (int) $local->format('G'), (int) $local->format('j'), (int) $local->format('n'), (int) $local->format('w')];
        $count = 0;
        foreach ($this->tasks as $task) {
            $p = $task['parsed'];
            $weekday = isset($p[4][$values[4]]) || ($values[4] === 0 && isset($p[4][7]));
            $day = isset($p[2][$values[2]]);
            // Traditional cron uses OR when both day fields are restricted.
            $dayMatches = str_starts_with($task['fields'][2], '*') || str_starts_with($task['fields'][4], '*') ? ($day && $weekday) : ($day || $weekday);
            if (!isset($p[0][$values[0]], $p[1][$values[1]], $p[3][$values[3]]) || !$dayMatches) continue;
            $id = 'schedule-' . hash('sha256', $task['name'] . ':' . (int) floor($now->getTimestamp() / 60));
            $this->queue->push($task['job'], $task['payload'], 0, $task['maxAttempts'], $id);
            $count++;
        }
        return $count;
    }

    /** Replay an inclusive interval, limited to 1440 actual minutes. */
    public function runBetween(\DateTimeImmutable $from, \DateTimeImmutable $through): int
    {
        $start = (int) floor($from->getTimestamp() / 60);
        $end = (int) floor($through->getTimestamp() / 60);
        if ($from > $through || $end - $start >= 1440) throw new \InvalidArgumentException('Invalid or excessively large replay interval');
        $count = 0;
        for ($minute = $start; $minute <= $end; $minute++) {
            $count += $this->runDue((new \DateTimeImmutable('@' . ($minute * 60))));
        }
        return $count;
    }

    private static function parseField(string $field, int $min, int $max): array
    {
        $values = [];
        foreach (explode(',', $field) as $part) {
            if (!preg_match('/^(\*|\d+|\d+-\d+)(?:\/(\d+))?$/D', $part, $match)) throw new \InvalidArgumentException('Invalid cron field');
            $step = isset($match[2]) ? (int) $match[2] : 1;
            if ($step < 1 || $step > $max - $min + 1) throw new \InvalidArgumentException('Invalid cron step');
            if ($match[1] === '*') { $start = $min; $end = $max; }
            elseif (str_contains($match[1], '-')) { [$start, $end] = array_map('intval', explode('-', $match[1])); }
            else { $start = (int) $match[1]; $end = $start; if (isset($match[2])) throw new \InvalidArgumentException('Cron steps require a range or wildcard'); }
            if ($start < $min || $end > $max || $start > $end) throw new \InvalidArgumentException('Cron field out of range');
            for ($n = $start; $n <= $end; $n += $step) $values[$n] = true;
        }
        return $values;
    }
}
