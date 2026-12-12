<?php
namespace Pluto\Queue;

/** Validation shared by the explicitly offline legacy migrations. */
final class LegacyState
{
    public static function jobs(string $json): array
    {
        $state = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($state) || (isset($state['jobs']) && !is_array($state['jobs']))) throw new \RuntimeException('Invalid legacy queue state');
        $jobs = [];
        foreach ($state['jobs'] ?? [] as $job) {
            if (!is_array($job) || !isset($job['id'], $job['job'], $job['payload'], $job['status'], $job['available_at'], $job['attempts'], $job['max_attempts'])
                || !is_string($job['id']) || $job['id'] === '' || strlen($job['id']) > 191 || !is_string($job['job']) || !is_array($job['payload'])
                || !in_array($job['status'], ['pending', 'reserved', 'completed', 'failed'], true)
                || !is_int($job['available_at']) || !is_int($job['attempts']) || $job['attempts'] < 0
                || !is_int($job['max_attempts']) || $job['max_attempts'] < 1
                || !array_key_exists('token', $job) || !array_key_exists('reserved_until', $job) || !array_key_exists('error', $job)
                || ($job['error'] !== null && !is_string($job['error']))
                || ($job['status'] === 'reserved' && (!is_string($job['token']) || $job['token'] === '' || !is_int($job['reserved_until'])))
                || ($job['status'] !== 'reserved' && ($job['token'] !== null || $job['reserved_until'] !== null))) {
                throw new \RuntimeException('Invalid legacy queue job');
            }
            $jobs[] = $job;
        }
        return $jobs;
    }
}
