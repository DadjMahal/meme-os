<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Agents;

use Illuminate\Support\Facades\DB;

/**
 * AN-021 — the fact sheet an agent is allowed to see.
 *
 * This class is the whole "AI is never the source of a number" rule (spec 13.1) made concrete: every value here is
 * computed by plain SQL over tables the deterministic pipeline already wrote, keyed by a stable fact id. The agent gets
 * this JSON and nothing else — no row handles, no secrets, no free queries. If a number is missing the fact is simply
 * absent, which the prompt turns into "unknown", not into a guess.
 *
 * The facts are per job key on purpose: a wallet analyst must not receive market-wide figures it cannot explain.
 */
final class FactSheet
{
    /**
     * @param array<string,mixed> $job catalog entry
     * @return array<string,mixed> fact id => scalar|array
     */
    public function build(array $job, int $windowStartS, int $windowEndS): array
    {
        return match ($job['key']) {
            'agent.market_analyst' => $this->market($windowStartS, $windowEndS),
            'agent.wallet_analyst' => $this->wallets($windowStartS, $windowEndS),
            'agent.token_analyst' => $this->tokens($windowStartS, $windowEndS),
            'agent.fraud_analyst' => $this->fraud(),
            'agent.performance_analyst' => $this->performance(),
            'agent.strategy_researcher' => $this->strategies(),
            // An unknown agent job gets an empty sheet rather than somebody else's facts. The runner then answers
            // "the facts are insufficient", which is the correct thing to say.
            default => [],
        };
    }

    /** @return array<string,mixed> */
    private function market(int $from, int $to): array
    {
        return array_filter([
            'market.events_in_window' => DB::table('market_events')
                ->whereBetween('event_time', [gmdate('c', $from), gmdate('c', $to)])->count(),
            'market.pools_total' => DB::table('market_events')->whereNotNull('pool_ref')->distinct()->count('pool_ref'),
            'market.latest_event_at' => DB::table('market_events')->max('event_time'),
            'market.alert_count' => DB::table('an_alerts')->count(),
        ], static fn ($v): bool => $v !== null);
    }

    /** @return array<string,mixed> */
    private function wallets(int $from, int $to): array
    {
        return array_filter([
            'wallets.tracked' => DB::table('an_metrics')->where('subject_type', 'wallet')->distinct()->count('subject_id'),
            'wallets.scored' => DB::table('an_scores')->where('subject_type', 'wallet')->distinct()->count('subject_id'),
            'wallets.alerting' => DB::table('an_alerts')->where('subject_type', 'wallet')->count(),
        ], static fn ($v): bool => $v !== null);
    }

    /** @return array<string,mixed> */
    private function tokens(int $from, int $to): array
    {
        return array_filter([
            'tokens.tracked' => DB::table('an_metrics')->where('subject_type', 'token')->distinct()->count('subject_id'),
            'tokens.scored' => DB::table('an_scores')->where('subject_type', 'token')->distinct()->count('subject_id'),
            'tokens.alerting' => DB::table('an_alerts')->where('subject_type', 'token')->count(),
        ], static fn ($v): bool => $v !== null);
    }

    /** @return array<string,mixed> */
    private function fraud(): array
    {
        return array_filter([
            'fraud.clusters' => DB::table('an_clusters')->count(),
            'fraud.wallets_in_clusters' => (int) DB::table('an_clusters')->sum('wallets_count'),
            // The most common signal is a fact, not an accusation: it says what the graph mostly looks like.
            'fraud.top_signal' => DB::table('an_clusters')->orderByDesc('wallets_count')->value('signal'),
        ], static fn ($v): bool => $v !== null);
    }

    /** @return array<string,mixed> */
    private function performance(): array
    {
        return array_filter([
            'sim.runs_total' => DB::table('simulation_runs')->count(),
            'sim.runs_completed' => DB::table('simulation_runs')->where('status', 'completed')->count(),
            'sim.paper_orders' => DB::table('paper_orders')->count(),
            'sim.paper_fills' => DB::table('paper_fills')->count(),
        ], static fn ($v): bool => $v !== null);
    }

    /** @return array<string,mixed> */
    private function strategies(): array
    {
        return array_filter([
            'strategies.total' => DB::table('strategies')->count(),
            'strategies.versions' => DB::table('strategy_versions')->count(),
        ], static fn ($v): bool => $v !== null);
    }
}
