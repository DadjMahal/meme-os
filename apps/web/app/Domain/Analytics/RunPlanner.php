<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

/**
 * "Should job J start a run right now, and for which window?" - PURE: no clock, no DB, no config.
 *
 * Line-by-line port of services/research/memeos_research/planner_ref.py. Both implementations
 * must agree on contracts/fixtures/analytics_planner_vectors.json (tests/Unit/Analytics).
 * Check order is part of the contract:
 *   disabled -> paused -> ai_paused -> circuit_open (not for manual) -> overlap -> due? -> budget -> run
 *
 * All operands are non-negative integers, so intdiv() equals Python's floor division.
 */
final class RunPlanner
{
    public const DEFAULTS = ['max_concurrency' => 1, 'catchup' => 'latest', 'failure_threshold' => 3, 'backoff_base_s' => 60, 'backoff_max_s' => 3600];

    /**
     * @param array<string,mixed> $job   one entry of contracts/analytics/v1/jobs.json
     * @param array<string,mixed> $state RunLedger::state()
     * @param array<string,mixed> $ctx   now_s, ai_paused, runs_today, cost_micro_usd_today
     * @param array<string,mixed> $cause {type: tick} | {type: event, subject} | {type: manual, request_id}
     * @return array<string,mixed>
     */
    public static function plan(array $job, array $state, array $ctx, array $cause): array
    {
        $now = (int) $ctx['now_s'];

        if (($job['enabled'] ?? false) !== true) {
            return self::skip('disabled');
        }
        if (($state['paused'] ?? false) === true) {
            return self::skip('paused');
        }
        if ($job['executor'] === 'ai_agent' && ($ctx['ai_paused'] ?? false) === true) {
            return self::skip('ai_paused');
        }
        if ($cause['type'] !== 'manual') {
            $until = self::circuitOpenUntil($job, $state);
            if ($until !== null && $now < $until) {
                return self::skip('circuit_open');
            }
        }
        if ((int) ($state['running'] ?? 0) >= (int) ($job['max_concurrency'] ?? self::DEFAULTS['max_concurrency'])) {
            return self::skip('overlap');
        }

        $decision = self::due($job, $state, $now, $cause);
        if ($decision === null) {
            return self::skip($cause['type'] === 'event' ? 'no_matching_trigger' : 'not_due');
        }

        $budget = $job['budget'] ?? null;
        if (is_array($budget) && $budget !== []) {
            if ((int) ($ctx['runs_today'] ?? 0) >= (int) $budget['max_runs_per_day']) {
                return self::skip('budget_runs');
            }
            if ((int) ($ctx['cost_micro_usd_today'] ?? 0) >= (int) $budget['max_cost_micro_usd_per_day']) {
                return self::skip('budget_cost');
            }
        }

        return $decision;
    }

    /** @param array<string,mixed> $job @param array<string,mixed> $state */
    public static function circuitOpenUntil(array $job, array $state): ?int
    {
        $threshold = (int) ($job['failure_threshold'] ?? self::DEFAULTS['failure_threshold']);
        $failures = (int) ($state['consecutive_failures'] ?? 0);
        if ($failures < $threshold || ($state['last_failure_at_s'] ?? null) === null) {
            return null;
        }
        $exp = min($failures - $threshold, 20);
        $delay = min((int) ($job['backoff_max_s'] ?? self::DEFAULTS['backoff_max_s']), (int) ($job['backoff_base_s'] ?? self::DEFAULTS['backoff_base_s']) * (1 << $exp));

        return (int) $state['last_failure_at_s'] + $delay;
    }

    public static function subjectMatches(string $pattern, string $subject): bool
    {
        return $subject === $pattern || str_starts_with($subject, $pattern . '.');
    }

    /**
     * @param array<string,mixed> $job @param array<string,mixed> $state @param array<string,mixed> $cause
     * @return array<string,mixed>|null
     */
    private static function due(array $job, array $state, int $now, array $cause): ?array
    {
        $triggers = $job['triggers'] ?? [];

        if ($cause['type'] === 'manual') {
            return self::run($job, 'manual', null, $now, $now, (string) $cause['request_id']);
        }

        if ($cause['type'] === 'event') {
            foreach ($triggers as $i => $t) {
                if ($t['type'] === 'event' && self::subjectMatches($t['subject'], (string) $cause['subject'])) {
                    $bucket = intdiv($now, (int) $t['debounce_s']) * (int) $t['debounce_s'];

                    return self::run($job, 'event', $i, $bucket, $bucket + (int) $t['debounce_s'], (string) $bucket);
                }
            }

            return null;
        }

        foreach ($triggers as $i => $t) { // cause = tick
            if ($t['type'] === 'schedule') {
                $every = (int) $t['every_s'];
                $offset = (int) ($t['offset_s'] ?? 0);
                if ($now < $offset) {
                    continue;
                }
                $newest = intdiv($now - $offset, $every) * $every + $offset - $every; // last CLOSED window
                $last = $state['last_window_start_s'][(string) $i] ?? null;
                if ($last !== null && (int) $last >= $newest) {
                    continue;
                }
                $missed = $last === null ? 0 : intdiv($newest - (int) $last, $every) - 1;
                $start = $newest;
                if ($last !== null && ($job['catchup'] ?? self::DEFAULTS['catchup']) === 'all') {
                    $start = (int) $last + $every; // oldest first, one window per tick
                }

                return self::run($job, 'schedule', $i, $start, $start + $every, (string) $start, $missed);
            }
            if ($t['type'] === 'agent_loop') {
                $gap = (int) $t['min_interval_s'];
                $finished = $state['last_finished_at_s'] ?? null;
                if ($finished !== null && $now < (int) $finished + $gap) {
                    continue;
                }

                return self::run($job, 'agent_loop', $i, $finished !== null ? (int) $finished : $now - $gap, $now, (string) intdiv($now, $gap));
            }
        }

        return null;
    }

    /** @return array<string,mixed> */
    private static function skip(string $reason): array
    {
        return ['action' => 'skip', 'reason' => $reason];
    }

    /** @param array<string,mixed> $job @return array<string,mixed> */
    private static function run(array $job, string $trigger, ?int $index, int $start, int $end, string $discriminator, int $missed = 0): array
    {
        return [
            'action' => 'run',
            'trigger' => $trigger,
            'window_start_s' => $start,
            'window_end_s' => $end,
            'dedupe_key' => $job['key'] . ':' . $trigger . ':' . ($index === null ? '-' : (string) $index) . ':' . $discriminator,
            'missed_windows' => $missed,
        ];
    }
}
