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
        $out = $this->tick->run($nowS ?? time(), ['type' => 'event', 'subject' => $subject], null, false);

        // The caller cares about jobs that LISTEN to this subject, whatever the planner then decided: a job that is
        // paused or disabled still listened, and saying so is more useful than silence. The jobs that do not listen
        // at all answer `no_matching_trigger` and are dropped here — that is the quiet, normal case.
        return array_values(array_filter($out, fn (array $row): bool => $this->listensTo($row['job'], $subject)));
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
