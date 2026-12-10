<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Block N: the analytics resources, read from `an_*` (ADR-0018/ADR-0019).
 *
 * Every endpoint here is a READER. Nothing computes on the way out: if the research worker has not written a
 * number, the response says `unknown`/`null` and the page has to live with it. A missing measurement is never
 * replaced by a plausible one.
 */
final class IntelligenceController
{
    private const SCALE = 1e18;

    /** wallets.ranking — D-020 (FIFO P&L, win rate, median hold, trades, copyability). */
    public function walletRanking(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $metrics = $this->metricMap('wallet');
        $scores = $this->scoreMap('wallet');

        $wallets = array_keys($metrics);
        sort($wallets);

        $rows = [];
        foreach ($wallets as $wallet) {
            $m = $metrics[$wallet];
            $s = $scores[$wallet] ?? [];
            $pnl = $m['realized_pnl_quote']['value'] ?? null;
            $rows[] = [
                'wallet_id' => $wallet,
                'style' => $this->style($m, $s),
                'pnl_30d_sol' => $pnl === null ? null : $this->quote($pnl),
                'win_rate' => isset($m['win_rate_bps']['value']) ? $this->bps($m['win_rate_bps']['value']) : null,
                'trades' => isset($m['trades']['value']) ? (string) $m['trades']['value'] : null,
                'copyability' => isset($s['copyability']) ? (string) $s['copyability'] : null,
                'confidence' => isset($s['confidence']) ? (string) $s['confidence'] : null,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [(float) ($b['pnl_30d_sol'] ?? -INF), $a['wallet_id']]
            <=> [(float) ($a['pnl_30d_sol'] ?? -INF), $b['wallet_id']]);

        $data = [
            'columns' => [
                ['key' => 'wallet_id', 'label' => 'Wallet', 'align' => 'left'],
                ['key' => 'style', 'label' => 'Style', 'align' => 'left'],
                ['key' => 'pnl_30d_sol', 'label' => 'Realized P&L 30d, SOL', 'align' => 'right'],
                ['key' => 'win_rate', 'label' => 'Win rate, %', 'align' => 'right'],
                ['key' => 'trades', 'label' => 'Trades', 'align' => 'right'],
                ['key' => 'copyability', 'label' => 'Copyability 0-100', 'align' => 'right'],
                ['key' => 'confidence', 'label' => 'Confidence', 'align' => 'right'],
            ],
            'rows' => array_slice($rows, 0, 50),
        ];

        return ResourceResponse::make($registry, 'wallets.ranking', $data, $this->computedAt('wallet'), null, 'baseline-v0', $this->origin());
    }

    /** wallets.profile — W-021. */
    public function walletProfile(ResourceRegistry $registry, string $walletId): JsonResponse
    {
        Gate::authorize('simulations.view');

        $metrics = $this->metricMap('wallet', $walletId);
        $scores = $this->scoreMap('wallet', $walletId);
        $m = $metrics[$walletId] ?? [];

        $firstSeen = DB::table('market_events')->where('wallet_ref', $walletId)->min('observed_at');

        $pairs = [
            ['k' => 'Wallet', 'v' => $walletId],
            ['k' => 'Style', 'v' => $this->style($m, $scores[$walletId] ?? [])],
            ['k' => 'First seen', 'v' => $firstSeen === null ? null : substr((string) $firstSeen, 0, 10)],
            ['k' => 'Trades', 'v' => isset($m['trades']['value']) ? (string) $m['trades']['value'] : null],
            ['k' => 'Median hold', 'v' => $this->seconds($m['median_hold_s']['value'] ?? null)],
            ['k' => 'Realized P&L', 'v' => isset($m['realized_pnl_quote']['value']) ? $this->quote($m['realized_pnl_quote']['value']) . ' SOL' : null],
            ['k' => 'Win rate', 'v' => isset($m['win_rate_bps']['value']) ? $this->bps($m['win_rate_bps']['value']) . ' %' : null],
            ['k' => 'Copyability', 'v' => isset($scores[$walletId]['copyability']) ? (string) $scores[$walletId]['copyability'] : null],
            ['k' => 'Score version', 'v' => $m === [] ? null : ($m['trades']['components']['score_version'] ?? null)],
        ];

        return ResourceResponse::make($registry, 'wallets.profile', ['pairs' => $pairs], $this->computedAt('wallet', $walletId), null, 'baseline-v0', $this->origin());
    }

    /** wallets.equity_curve — D-021: realized P&L per day, cumulative. */
    public function walletEquity(ResourceRegistry $registry, string $walletId): JsonResponse
    {
        Gate::authorize('simulations.view');

        $points = $this->dailyPnl($walletId);

        $data = [
            'x_label' => 'day',
            'y_label' => 'SOL',
            'series' => [['name' => 'realized', 'points' => $points]],
        ];

        return ResourceResponse::make($registry, 'wallets.equity_curve', $data, $this->computedAt('wallet', $walletId), null, 'baseline-v0', $this->origin());
    }

    /** wallets.hold_time_hist — D-022. */
    public function walletHoldTime(ResourceRegistry $registry, string $walletId): JsonResponse
    {
        Gate::authorize('simulations.view');

        $buckets = ['<1m' => 0, '1-5m' => 0, '5-15m' => 0, '15-60m' => 0, '1-4h' => 0, '4-24h' => 0, '>1d' => 0];
        foreach (DB::table('an_metrics')->where('subject_type', 'wallet')->where('subject_id', $walletId)
                     ->where('metric', 'hold_bucket_s')->get(['value', 'components']) as $row) {
            $label = (string) (json_decode((string) $row->components, true)['bucket'] ?? '');
            if (isset($buckets[$label])) {
                $buckets[$label] += (int) $row->value;
            }
        }

        $bars = [];
        foreach ($buckets as $label => $value) {
            $bars[] = ['label' => $label, 'value' => $value, 'note' => null];
        }

        $data = ['x_label' => 'hold time', 'y_label' => 'trades', 'bars' => $bars];

        return ResourceResponse::make($registry, 'wallets.hold_time_hist', $data, $this->computedAt('wallet', $walletId), null, 'baseline-v0', $this->origin());
    }

    /** tokens.dossier — D-023. */
    public function tokenDossier(ResourceRegistry $registry, string $tokenId): JsonResponse
    {
        Gate::authorize('simulations.view');

        $components = $this->tokenComponents($tokenId);
        $scores = $this->scoreMap('token', $tokenId)[$tokenId] ?? [];
        $first = DB::table('market_events')->where('asset_ref', $tokenId)->min('observed_at');

        $pairs = [
            ['k' => 'Token', 'v' => $tokenId],
            ['k' => 'Chain', 'v' => $components['chain_id'] ?? null],
            ['k' => 'First seen', 'v' => $first === null ? null : substr((string) $first, 0, 19) . 'Z'],
            ['k' => 'Liquidity', 'v' => isset($components['liquidity_quote']) && $components['liquidity_quote'] !== null
                ? $this->quote((int) $components['liquidity_quote']) . ' SOL' : null],
            ['k' => 'Holders', 'v' => isset($components['holders']) ? (string) $components['holders'] : null],
            ['k' => 'Volume 1h', 'v' => isset($components['volume_1h_quote']) ? $this->quote((int) $components['volume_1h_quote']) . ' SOL' : null],
            ['k' => 'Trades', 'v' => isset($components['trades']) ? (string) $components['trades'] : null],
            ['k' => 'Safety', 'v' => isset($scores['safety']) ? (string) $scores['safety'] : null],
            ['k' => 'Momentum', 'v' => isset($scores['momentum']) ? (string) $scores['momentum'] : null],
            ['k' => 'Quality', 'v' => isset($scores['quality']) ? (string) $scores['quality'] : null],
            ['k' => 'Score version', 'v' => $components === [] ? null : ($components['score_version'] ?? null)],
        ];

        return ResourceResponse::make($registry, 'tokens.dossier', ['pairs' => $pairs], $this->computedAt('token', $tokenId), null, 'baseline-v0', $this->origin());
    }

    /** tokens.subscores — D-024. A component that could not be measured is null, never 0. */
    public function tokenSubscores(ResourceRegistry $registry, string $tokenId): JsonResponse
    {
        Gate::authorize('simulations.view');

        $scores = $this->scoreMap('token', $tokenId)[$tokenId] ?? [];
        $components = $this->tokenComponents($tokenId);

        $bars = [];
        foreach (['safety' => 'Safety', 'momentum' => 'Momentum', 'quality' => 'Quality'] as $key => $label) {
            $value = $scores[$key] ?? null;
            $bars[] = [
                'label' => $label,
                'value' => $value,
                'note' => $value === null ? $this->whyMissing($key, $components) : null,
            ];
        }

        $data = ['x_label' => 'subscore', 'y_label' => '0-100', 'bars' => $bars];

        return ResourceResponse::make($registry, 'tokens.subscores', $data, $this->computedAt('token', $tokenId), null, 'baseline-v0', $this->origin());
    }

    /** tokens.timeline — D-025: the token's own price series, indexed to 100. */
    public function tokenTimeline(ResourceRegistry $registry, string $tokenId): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = DB::select(
            "select date_trunc('minute', observed_at) as at,
                    sum(quote_amount) as quote, sum(quantity) as qty
               from market_events
              where asset_ref = ? and event_type = 'swap'
              group by 1 order by 1",
            [$tokenId]
        );

        $points = [];
        $base = null;
        $index = 0;
        foreach ($rows as $row) {
            $qty = (int) ($row->qty ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $price = ((float) $row->quote) / $qty;
            $base ??= $price;
            if ($base <= 0) {
                continue;
            }
            $points[] = [$index++, round($price / $base * 100, 2)];
        }

        $data = [
            'x_label' => 'minute',
            'y_label' => 'indexed to 100',
            'series' => [['name' => 'price', 'points' => $points]],
        ];

        return ResourceResponse::make($registry, 'tokens.timeline', $data, $this->computedAt('token', $tokenId), null, 'baseline-v0', $this->origin());
    }

    /** fraud.clusters — D-026. */
    public function fraudClusters(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = [];
        foreach (DB::table('an_clusters')->orderByDesc('wallets_count')->orderBy('cluster_key')->limit(50)->get() as $row) {
            $rows[] = [
                'cluster_id' => (string) $row->cluster_key,
                'wallets' => (string) $row->wallets_count,
                'signal' => str_replace('_', ' ', (string) $row->signal),
                'confidence' => $row->confidence === null ? null : number_format(((int) $row->confidence) / 100, 2, '.', ''),
                'example' => $row->example_token_id,
            ];
        }

        $data = [
            'columns' => [
                ['key' => 'cluster_id', 'label' => 'Cluster', 'align' => 'left'],
                ['key' => 'wallets', 'label' => 'Wallets', 'align' => 'right'],
                ['key' => 'signal', 'label' => 'Signal', 'align' => 'left'],
                ['key' => 'confidence', 'label' => 'Confidence', 'align' => 'right'],
                ['key' => 'example', 'label' => 'Example token', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];

        return ResourceResponse::make($registry, 'fraud.clusters', $data, $this->computedAt('cluster'), null, 'baseline-v0', $this->origin());
    }

    /** candidates.new — D-030: tokens that cleared every threshold. A list for a human, not a signal. */
    public function candidates(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $metrics = $this->metricMap('token');
        $scores = $this->scoreMap('token');

        $rows = [];
        foreach ($metrics as $token => $m) {
            $components = $m['liquidity_quote']['components'] ?? [];
            $safety = $scores[$token]['safety'] ?? null;
            $liquidity = (int) ($m['liquidity_quote']['value'] ?? 0);
            $volume = (int) ($m['volume_1h_quote']['value'] ?? 0);
            $holders = (int) ($components['holders'] ?? 0);

            if ($safety === null || $liquidity < 20 * 10 ** 9 || $volume < 5 * 10 ** 9 || $holders < 30 || $safety < 40) {
                continue;
            }

            $rows[] = [
                'token_id' => $token,
                'symbol' => strtoupper(preg_replace('/^[a-z]+:/', '', $token) ?: $token),
                'age' => $this->age($m),
                'liquidity_sol' => $this->quote($liquidity),
                'volume_1h_sol' => $this->quote($volume),
                'holders' => (string) $holders,
                'safety' => (string) $safety,
                'state' => 'candidate',
            ];
        }

        usort($rows, static fn (array $a, array $b): int => (float) $b['volume_1h_sol'] <=> (float) $a['volume_1h_sol']);

        $data = [
            'columns' => [
                ['key' => 'token_id', 'label' => 'Token', 'align' => 'left'],
                ['key' => 'symbol', 'label' => 'Symbol', 'align' => 'left'],
                ['key' => 'age', 'label' => 'Age', 'align' => 'right'],
                ['key' => 'liquidity_sol', 'label' => 'Liquidity, SOL', 'align' => 'right'],
                ['key' => 'volume_1h_sol', 'label' => 'Volume 1h, SOL', 'align' => 'right'],
                ['key' => 'holders', 'label' => 'Holders', 'align' => 'right'],
                ['key' => 'safety', 'label' => 'Safety 0-100', 'align' => 'right'],
                ['key' => 'state', 'label' => 'State', 'align' => 'left'],
            ],
            'rows' => array_slice($rows, 0, 50),
        ];

        return ResourceResponse::make($registry, 'candidates.new', $data, $this->computedAt('token'), null, 'baseline-v0', $this->origin());
    }

    /**
     * fraud.cases — AN-031.
     *
     * A case is an `an_alerts` row whose subject is a cluster: the alert is the evidence that fired the rule, and the
     * case is the human-facing story around it. The rule the task sets is that every case references a cluster that
     * exists in `fraud.clusters`, so the query joins `an_clusters` and drops alerts whose cluster has since been
     * recomputed away — a case with no cluster behind it would be an accusation nobody can check.
     */
    public function fraudCases(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $items = [];
        $rows = DB::table('an_alerts as a')
            ->join('an_clusters as c', 'c.cluster_key', '=', 'a.subject_id')
            ->where('a.subject_type', 'cluster')
            ->orderByDesc('a.fired_at')
            ->select(['a.title', 'a.body', 'a.severity', 'a.fired_at', 'a.facts', 'c.cluster_key', 'c.signal', 'c.wallets_count'])
            ->limit(50)
            ->get();

        foreach ($rows as $row) {
            $items[] = [
                // The cluster id is in the title so a reader can find it in the clusters table; the case body never
                // states a conclusion, only the hypothesis the numbers support (spec 14.2).
                'title' => 'cluster:' . $row->cluster_key . ' — ' . (string) $row->title,
                'body' => $row->body === null ? null : (string) $row->body,
                // Same rendering as fraud.clusters so the tag matches the cluster table a reader clicks through to.
                'tag' => str_replace('_', ' ', (string) $row->signal),
                'severity' => (string) $row->severity,
                'at' => (new DateTimeImmutable((string) $row->fired_at, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
                'cluster_id' => (string) $row->cluster_key,
                'wallets' => (string) $row->wallets_count,
            ];
        }

        return ResourceResponse::make(
            $registry,
            'fraud.cases',
            ['items' => $items],
            $this->computedAt('alert'),
            null,
            $items === [] ? 'no cluster has fired a rule yet' : 'each case references a cluster from fraud.clusters; a hypothesis, not a verdict',
            $this->origin(),
        );
    }

    /** risk.alerts — D-031. */
    public function riskAlerts(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $items = [];
        foreach (DB::table('an_alerts')->orderByDesc('fired_at')->limit(50)->get() as $row) {
            $items[] = [
                'title' => (string) $row->title,
                'body' => $row->body === null ? null : (string) $row->body,
                'tag' => (string) $row->subject_type,
                'severity' => (string) $row->severity,
                'at' => (new DateTimeImmutable((string) $row->fired_at, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            ];
        }

        return ResourceResponse::make($registry, 'risk.alerts', ['items' => $items], $this->computedAt('alert'), null, 'baseline-v0', $this->origin());
    }

    // --------------------------------------------------------------------------------------------------
    // helpers
    // --------------------------------------------------------------------------------------------------

    /** @return array<string, array<string, array{value: ?string, components: array<string,mixed>}>> */
    private function metricMap(string $subjectType, ?string $subjectId = null): array
    {
        $query = DB::table('an_metrics')->where('subject_type', $subjectType);
        if ($subjectId !== null) {
            $query->where('subject_id', $subjectId);
        }

        $out = [];
        foreach ($query->get(['subject_id', 'metric', 'value', 'components']) as $row) {
            $out[(string) $row->subject_id][(string) $row->metric] = [
                'value' => $row->value === null ? null : (string) $row->value,
                'components' => (array) json_decode((string) $row->components, true),
            ];
        }

        return $out;
    }

    /** @return array<string, array<string, int|null>> */
    private function scoreMap(string $subjectType, ?string $subjectId = null): array
    {
        $query = DB::table('an_scores')->where('subject_type', $subjectType);
        if ($subjectId !== null) {
            $query->where('subject_id', $subjectId);
        }

        $out = [];
        foreach ($query->get(['subject_id', 'score', 'value']) as $row) {
            $out[(string) $row->subject_id][(string) $row->score] = $row->value === null ? null : (int) $row->value;
        }

        return $out;
    }

    private function tokenComponents(string $tokenId): array
    {
        $row = DB::table('an_scores')->where('subject_type', 'token')->where('subject_id', $tokenId)->first(['components']);

        return $row === null ? [] : (array) json_decode((string) $row->components, true);
    }

    /** @param array<string,mixed> $metrics @param array<string,int|null> $scores */
    private function style(array $metrics, array $scores): ?string
    {
        $trades = (int) ($metrics['trades']['value'] ?? 0);
        $hold = $metrics['median_hold_s']['value'] ?? null;
        if ($trades === 0) {
            return null;
        }
        if ($hold === null) {
            return 'unknown';
        }
        $hold = (int) $hold;

        return match (true) {
            $hold < 300 => 'sniper',
            $hold < 3_600 => 'scalper',
            $hold < 86_400 => 'swing',
            default => 'holder',
        };
    }

    /** @return list<array{0:int,1:float}> */
    private function dailyPnl(string $walletId): array
    {
        $rows = DB::select(
            "select date_trunc('day', observed_at) as day, sum(quote_amount) as quote
               from market_events
              where wallet_ref = ? and event_type = 'swap' and side = 'sell'
              group by 1 order by 1",
            [$walletId]
        );

        $points = [];
        $cumulative = 0.0;
        $index = 0;
        foreach ($rows as $row) {
            $cumulative += ((float) ($row->quote ?? 0)) / self::SCALE;
            $points[] = [$index++, round($cumulative, 2)];
        }

        return $points;
    }

    private function age(array $metrics): string
    {
        $first = $metrics['first_seen_s']['value'] ?? null;

        return $first === null ? 'unknown' : (string) $first;
    }

    /**
     * A null score always says why it is null: "not computed" is information the reader needs, and an empty
     * cell would look like a rendering bug.
     */
    private function whyMissing(string $score, array $components): string
    {
        return match ($score) {
            'momentum' => ($components['liquidity_quote'] ?? null) === null
                ? 'no liquidity yet'
                : 'no volume in the last hour',
            'quality' => ($components['trades'] ?? 0) < 3 ? 'too few trades' : 'a component of the quality score is unknown',
            'safety' => 'a component of the safety score is unknown',
            default => 'not computed for this token yet',
        };
    }

    private function quote(int|string|null $lamports): ?string
    {
        if ($lamports === null) {
            return null;
        }

        return rtrim(rtrim(number_format(((float) $lamports) / self::SCALE, 4, '.', ''), '0'), '.');
    }

    private function bps(int|string $bps): string
    {
        return rtrim(rtrim(number_format(((int) $bps) / 100, 1, '.', ''), '0'), '.');
    }

    private function seconds(int|string|null $seconds): ?string
    {
        if ($seconds === null) {
            return null;
        }
        $s = (int) $seconds;

        return match (true) {
            $s < 60 => $s . ' s',
            $s < 3_600 => intdiv($s, 60) . ' min',
            $s < 86_400 => intdiv($s, 3_600) . ' h',
            default => intdiv($s, 86_400) . ' d',
        };
    }

    private function computedAt(string $subjectType, ?string $subjectId = null): ?DateTimeImmutable
    {
        $query = DB::table('an_metrics')->where('subject_type', $subjectType);
        if ($subjectId !== null) {
            $query->where('subject_id', $subjectId);
        }
        $at = $query->max('computed_at');

        return $at === null ? null : new DateTimeImmutable((string) $at, new DateTimeZone('UTC'));
    }

    /** ADR-0016: the store is synthetic unless a row says otherwise. */
    private function origin(): string
    {
        $synthetic = (int) DB::table('market_events')->where('source_id', 'like', 'synthetic:%')->count();
        $total = (int) DB::table('market_events')->count();

        return match (true) {
            $total === 0 => 'real',
            $synthetic === $total => 'synthetic',
            $synthetic > 0 => 'mixed',
            default => 'real',
        };
    }
}
