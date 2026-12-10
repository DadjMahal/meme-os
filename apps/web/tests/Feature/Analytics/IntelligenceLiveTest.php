<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Block N, rule L for the ten analytics resources: the endpoints read `an_*` and never compute a number, an
 * empty store answers an empty table, unknown is null and not zero, and the origin comes from the rows.
 */
final class IntelligenceLiveTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => 'analyst']);
    }

    private function metric(string $type, string $id, string $metric, ?int $value, string $scale = 'quote_lamports', array $components = []): void
    {
        DB::table('an_metrics')->insert([
            'subject_type' => $type, 'subject_id' => $id, 'metric' => $metric, 'value' => $value,
            'scale' => $scale, 'window_start_s' => 0, 'window_end_s' => 100, 'components' => json_encode($components),
            'score_version' => 'baseline-v0',
        ]);
    }

    private function score(string $type, string $id, string $score, ?int $value, array $components = []): void
    {
        DB::table('an_scores')->insert([
            'subject_type' => $type, 'subject_id' => $id, 'score' => $score, 'value' => $value,
            'components' => json_encode($components), 'score_version' => 'baseline-v0',
        ]);
    }

    private function event(string $id, string $token, ?string $wallet, ?string $side, string $at = '2026-12-01 10:00:00Z', ?int $qty = null, ?int $quote = null): void
    {
        DB::table('market_events')->insert([
            'event_id' => str_pad(substr($id, 0, 60), 64, 'x'), 'source_id' => 'synthetic:demo:1',
            'source_event_id' => $id, 'revision' => 0, 'event_type' => 'swap', 'finality' => 'finalized',
            'chain_id' => 'synthetic-1', 'event_time' => $at, 'observed_at' => $at, 'processed_at' => $at,
            'asset_ref' => $token, 'pool_ref' => 'pool:' . str_replace('token:', '', $token),
            'wallet_ref' => $wallet, 'side' => $side, 'quantity' => $qty, 'quote_amount' => $quote,
            'quality_flags' => '[]',
        ]);
    }

    public function test_the_wallet_ranking_reads_the_metrics_and_sorts_by_pnl(): void
    {
        Sanctum::actingAs($this->user());
        $this->metric('wallet', 'wallet:a', 'realized_pnl_quote', 5 * 10 ** 18);
        $this->metric('wallet', 'wallet:a', 'win_rate_bps', 5_500, 'bps');
        $this->metric('wallet', 'wallet:a', 'trades', 40, 'count');
        $this->score('wallet', 'wallet:a', 'copyability', 66);
        $this->score('wallet', 'wallet:a', 'confidence', 20);
        $this->metric('wallet', 'wallet:b', 'realized_pnl_quote', 9 * 10 ** 18);

        $rows = $this->getJson('/api/v1/wallets')->assertOk()->json('data.rows');

        $this->assertSame('wallet:b', $rows[0]['wallet_id'], 'the larger P&L comes first');
        $this->assertSame('wallet:a', $rows[1]['wallet_id']);
        $this->assertSame('5', $rows[1]['pnl_30d_sol']);
        $this->assertSame('55', $rows[1]['win_rate']);
        $this->assertSame('40', $rows[1]['trades']);
        $this->assertSame('66', $rows[1]['copyability']);
    }

    public function test_the_wallet_profile_answers_unknown_instead_of_zero(): void
    {
        Sanctum::actingAs($this->user());
        $this->metric('wallet', 'wallet:a', 'trades', 3, 'count');

        $pairs = $this->getJson('/api/v1/wallets/wallet:a/profile')->assertOk()->json('data.pairs');
        $byKey = [];
        foreach ($pairs as $pair) {
            $byKey[$pair['k']] = $pair['v'];
        }

        $this->assertSame('3', $byKey['Trades']);
        $this->assertNull($byKey['Median hold'], 'a metric nobody wrote is null, not 0 s');
        $this->assertNull($byKey['Realized P&L']);
    }

    public function test_the_token_subscores_explain_a_missing_component(): void
    {
        Sanctum::actingAs($this->user());
        $this->score('token', 'token:a', 'safety', 73, ['trades' => 10, 'liquidity_quote' => null]);

        $bars = $this->getJson('/api/v1/tokens/token:a/subscores')->assertOk()->json('data.bars');
        $byLabel = [];
        foreach ($bars as $bar) {
            $byLabel[$bar['label']] = $bar;
        }

        $this->assertSame(73, $byLabel['Safety']['value']);
        $this->assertNull($byLabel['Momentum']['value']);
        $this->assertSame('no liquidity yet', $byLabel['Momentum']['note']);
        $this->assertNotNull($byLabel['Quality']['note'], 'a null score always says why');
    }

    public function test_the_alerts_come_from_the_alert_table(): void
    {
        Sanctum::actingAs($this->user());
        DB::table('an_alerts')->insert([
            'rule_key' => 'liquidity_drop', 'subject_type' => 'pool', 'subject_id' => 'pool:a',
            'severity' => 'bad', 'title' => 'Liquidity removed 90%', 'body' => 'pool:a fell',
            'facts' => '{"drop_bps":9000}', 'dedupe_key' => 'liquidity_drop:pool:a:1',
            'score_version' => 'baseline-v0',
        ]);

        $items = $this->getJson('/api/v1/risk/alerts')->assertOk()->json('data.items');

        $this->assertCount(1, $items);
        $this->assertSame('Liquidity removed 90%', $items[0]['title']);
        $this->assertSame('bad', $items[0]['severity']);
        $this->assertSame('pool', $items[0]['tag']);
    }

    public function test_the_clusters_table_reports_the_members_count_and_the_signal(): void
    {
        Sanctum::actingAs($this->user());
        DB::table('an_clusters')->insert([
            'cluster_key' => 'cluster:abc', 'signal' => 'shared_funding', 'wallets' => '["w1","w2","w3"]',
            'wallets_count' => 3, 'confidence' => 42, 'example_token_id' => 'token:a',
            'score_version' => 'baseline-v0',
        ]);

        $rows = $this->getJson('/api/v1/fraud/clusters')->assertOk()->json('data.rows');

        $this->assertCount(1, $rows);
        $this->assertSame('cluster:abc', $rows[0]['cluster_id']);
        $this->assertSame('3', $rows[0]['wallets']);
        $this->assertSame('shared funding', $rows[0]['signal']);
        $this->assertSame('0.42', $rows[0]['confidence']);
    }

    public function test_a_candidate_must_clear_every_threshold(): void
    {
        Sanctum::actingAs($this->user());
        $rich = ['liquidity_quote' => 100 * 10 ** 9, 'holders' => 50, 'volume_1h_quote' => 20 * 10 ** 9];
        $this->metric('token', 'token:rich', 'liquidity_quote', 100 * 10 ** 9, 'quote_lamports', $rich);
        $this->metric('token', 'token:rich', 'volume_1h_quote', 20 * 10 ** 9, 'quote_lamports', $rich);
        $this->score('token', 'token:rich', 'safety', 80, $rich);

        $thin = ['liquidity_quote' => 1 * 10 ** 9, 'holders' => 5, 'volume_1h_quote' => 1 * 10 ** 9];
        $this->metric('token', 'token:thin', 'liquidity_quote', 1 * 10 ** 9, 'quote_lamports', $thin);
        $this->metric('token', 'token:thin', 'volume_1h_quote', 1 * 10 ** 9, 'quote_lamports', $thin);
        $this->score('token', 'token:thin', 'safety', 90, $thin);

        $rows = $this->getJson('/api/v1/market/candidates')->assertOk()->json('data.rows');

        $this->assertCount(1, $rows);
        $this->assertSame('token:rich', $rows[0]['token_id']);
        $this->assertSame('80', $rows[0]['safety']);
    }

    public function test_the_timeline_is_indexed_to_100(): void
    {
        Sanctum::actingAs($this->user());
        $this->event('t1', 'token:a', 'wallet:a', 'buy', '2026-12-01 10:00:00Z', 100, 10_000);
        $this->event('t2', 'token:a', 'wallet:a', 'buy', '2026-12-01 10:01:00Z', 100, 20_000);

        $points = $this->getJson('/api/v1/tokens/token:a/timeline')->assertOk()->json('data.series.0.points');

        $this->assertCount(2, $points);
        $this->assertSame(100.0, (float) $points[0][1], 'the first point is the index base');
        $this->assertSame(200.0, (float) $points[1][1], 'double the price is 200');
    }

    public function test_a_deep_token_reports_its_hold_time_buckets(): void
    {
        Sanctum::actingAs($this->user());
        DB::table('an_metrics')->insert([
            'subject_type' => 'wallet', 'subject_id' => 'wallet:a', 'metric' => 'hold_bucket_s', 'value' => 7,
            'scale' => 'count', 'window_start_s' => 0, 'window_end_s' => 1,
            'components' => json_encode(['bucket' => '<1m']), 'score_version' => 'baseline-v0',
        ]);

        $bars = $this->getJson('/api/v1/wallets/wallet:a/hold-times')->assertOk()->json('data.bars');
        $labels = array_column($bars, 'label');

        $this->assertSame(['<1m', '1-5m', '5-15m', '15-60m', '1-4h', '4-24h', '>1d'], $labels);
        $this->assertSame(7, $bars[0]['value']);
        $this->assertSame(0, $bars[1]['value']);
    }

    public function test_every_analytics_resource_is_live_in_the_registry(): void
    {
        $contract = json_decode((string) file_get_contents(config('memeos.contracts_path') . '/ui/v1/resources.json'), true);
        foreach ([
            'wallets.ranking', 'wallets.profile', 'wallets.equity_curve', 'wallets.hold_time_hist',
            'tokens.dossier', 'tokens.subscores', 'tokens.timeline', 'fraud.clusters',
            'candidates.new', 'risk.alerts',
        ] as $key) {
            $this->assertSame('live', $contract['resources'][$key]['status'], "{$key} must be live");
        }
    }

    public function test_a_guest_gets_nothing(): void
    {
        $this->getJson('/api/v1/wallets')->assertUnauthorized();
        $this->getJson('/api/v1/risk/alerts')->assertUnauthorized();
    }
}
