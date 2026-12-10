<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

/**
 * AN-003 — a bus event starts analysis.
 *
 * The debounce that matters is not implemented here: `RunPlanner::due()` already folds an event into a fixed bucket
 * (`floor(now / debounce_s) * debounce_s`) and puts that bucket in the dedupe key, so the hundredth swap in the same
 * five-minute window hits the same key and loses the race to the first one. This class only carries the subject from
 * the consumer to the tick, and keeps the two planes apart: a bus event can start analysis, never change a number.
 */
final class EventTrigger
{
    public function __construct(
        private readonly AnalyticsTick $tick,
        private readonly JobCatalog $catalog,
    ) {
    }

    /**
     * @return list<array{job:string,decision:array<string,mixed>,run_id:string|null}> jobs that listen to the subject
     */
    public function fire(string $subject, ?int $nowS = null): array
    {
        $now = $nowS ?? time();

        // A sim event carries the run id: `sim.evt.v1.<run_id>.completed`. The catalog describes the *shape* of an
        // event, not one run's address, so the id segment is dropped before planning. Without this the catalog entry
        // `sim.evt.v1.completed` matches nothing the bus ever publishes, and the job silently never starts.
        $candidates = array_values(array_unique([$subject, self::canonical($subject)]));

        $out = [];
        foreach ($candidates as $candidate) {
            foreach ($this->tick->run($now, ['type' => 'event', 'subject' => $candidate], null, false) as $row) {
                // The caller cares about jobs that LISTEN to this subject, whatever the planner then decided: a job
                // that is paused or disabled still listened, and saying so is more useful than silence. The jobs that
                // do not listen at all answer `no_matching_trigger` and are dropped here — the quiet, normal case.
                if (! $this->listensTo($row['job'], $candidate)) {
                    continue;
                }
                $out[$row['job']] ??= $row;
            }
        }

        return array_values($out);
    }

    /**
     * `sim.evt.v1.<run_id>.completed` -> `sim.evt.v1.completed`.
     *
     * Only the second-to-last segment is dropped, and only when the subject has five or more segments, so
     * `market.events.v1.swap` and `research.result.v1.<task>` come back unchanged.
     */
    public static function canonical(string $subject): string
    {
        $parts = explode('.', $subject);
        $n = count($parts);
        if ($n < 5) {
            return $subject;
        }

        unset($parts[$n - 2]);

        return implode('.', $parts);
    }

    private function listensTo(string $jobKey, string $subject): bool
    {
        $job = $this->catalog->find($jobKey);
        foreach (($job['triggers'] ?? []) as $trigger) {
            if ($trigger['type'] === 'event' && RunPlanner::subjectMatches((string) $trigger['subject'], $subject)) {
                return true;
            }
        }

        return false;
    }
}
