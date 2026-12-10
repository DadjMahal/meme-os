<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Models\User;
use Database\Seeders\AiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * AN-020, AN-030, AN-031 — the three analytics resources that were still mocks.
 *
 * The assertions are about honesty rather than formatting: a budget tile must be a value the ledger can back up, an
 * AI insight must say it came from a stub, and a fraud case must be attached to a cluster someone can open.
 */
final class AnalyticsLiveResourcesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'analyst'): User
    {
        return User::factory()->create(['role' => $role]);
    }

    /** @return string the run id, so an insight can point at the run that produced it */
    private function ledgerRun(string $jobKey, int $claimedAt, string $status = 'succeeded', int $costMicroUsd = 0): string
    {
        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('analysis_runs')->insert([
            'id' => $id,
            'job_key' => $jobKey,
            'trigger' => 'schedule',
            'dedupe_key' => $jobKey . ':schedule:0:' . $claimedAt,
            'window_start_s' => $claimedAt,
            'window_end_s' => $claimedAt + 60,
            'missed_windows' => 0,
            'executor' => 'ai_agent',
            'status' => $status,
            'correlation_id' => (string) \Illuminate\Support\Str::uuid(),
            'claimed_at_s' => $claimedAt,
            'finished_at_s' => $claimedAt + 5,
            'cost_micro_usd' => $costMicroUsd,
        ]);

        return $id;
    }

    private function insight(string $kind, string $jobKey, ?string $modelRef, string $severity = 'info'): void
    {
        // `insights.run_id` is NOT NULL and carries an FK, so the test writes the run the insight belongs to. Every
        // insight in production has one too: an interpretation with no run behind it could not be traced back.
        $runId = $this->ledgerRun($jobKey, time() - 60);
        DB::table('insights')->insert([
            'run_id' => $runId,
            'job_key' => $jobKey,
            'subject_type' => 'market',
            'subject_id' => null,
            'kind' => $kind,
            'output' => 'insight',
            'severity' => $severity,
            'title' => 'a title',
            'body' => 'a body',
            'facts' => json_encode([]),
            'model_ref' => $modelRef,
            'status' => 'new',
        ]);
    }

    public function test_the_budget_tiles_count_the_same_ledger_the_planner_reads(): void
    {
        (new AiCatalogSeeder())->run();
        Sanctum::actingAs($this->user());

        $now = time();
        $this->ledgerRun('agent.wallet_analyst', $now - 10, 'succeeded', 250_000);
        $this->ledgerRun('agent.wallet_analyst', $now - 20, 'failed');
        $this->ledgerRun('ops.outbox_backlog', $now - 30);

        $tiles = collect($this->getJson('/api/v1/analytics/budgets')->assertOk()->json('data.tiles'))->keyBy('label');

        $this->assertSame('2', $tiles['Agent runs today']['value']);
        $this->assertSame('0.25', $tiles['Agent cost today']['value']);
        $this->assertSame('1', $tiles['Deterministic runs today']['value']);
        $this->assertSame('1', $tiles['Failed runs 24h']['value'], 'a failed run is counted, not hidden');
    }

    public function test_the_agent_cap_is_the_sum_of_the_enabled_agents_only(): void
    {
        // AN-041 enabled all six agents, so the cap is 96+48+96+8+2+48 = 298 runs. The number is asserted as the
        // exact sum of the catalog: if somebody enables or disables an agent, this test tells them the screen moved.
        Sanctum::actingAs($this->user());
        $catalog = json_decode((string) file_get_contents(config('memeos.contracts_path') . '/analytics/v1/jobs.json'), true);
        $expected = 0;
        foreach ($catalog['jobs'] as $job) {
            if ($job['enabled'] === true && ($job['budget'] ?? null) !== null) {
                $expected += (int) $job['budget']['max_runs_per_day'];
            }
        }

        $tiles = collect($this->getJson('/api/v1/analytics/budgets')->assertOk()->json('data.tiles'))->keyBy('label');

        $this->assertSame('0', $tiles['Agent runs today']['value'], 'zero runs is a real zero');
        $this->assertSame('cap ' . $expected, $tiles['Agent runs today']['hint']);
    }

    public function test_an_insight_from_the_stub_is_badged_as_a_stub(): void
    {
        (new AiCatalogSeeder())->run();
        Sanctum::actingAs($this->user());
        $this->insight('ai_interpretation', 'agent.wallet_analyst', 'local-stub/stub-1');

        $item = $this->getJson('/api/v1/analytics/insights')->assertOk()->json('data.items.0');

        $this->assertTrue($item['stub'], 'a local provider means no real model answered');
        $this->assertSame('STUB — не справжній AI', $item['badge']);
        $this->assertSame('ai_interpretation', $item['kind']);
    }

    public function test_a_deterministic_insight_names_no_model_and_carries_no_badge(): void
    {
        Sanctum::actingAs($this->user());
        $this->insight('derived_metric', 'ops.outbox_backlog', null);

        $item = $this->getJson('/api/v1/analytics/insights')->assertOk()->json('data.items.0');

        $this->assertFalse($item['stub']);
        $this->assertNull($item['badge']);
        $this->assertNull($item['model_ref']);
    }

    public function test_a_fraud_case_references_a_cluster_that_exists(): void
    {
        Sanctum::actingAs($this->user());
        DB::table('an_clusters')->insert([
            'cluster_key' => 'cluster-a', 'signal' => 'wash_loop', 'wallets' => json_encode(['w1', 'w2']),
            'wallets_count' => 2, 'confidence' => 80, 'score_version' => 'baseline-v0',
        ]);
        DB::table('an_alerts')->insert([
            'rule_key' => 'wash_loop', 'subject_type' => 'cluster', 'subject_id' => 'cluster-a',
            'severity' => 'bad', 'title' => 'volume circulates', 'body' => 'net flow near zero',
            'facts' => json_encode([]), 'dedupe_key' => 'k1', 'score_version' => 'baseline-v0',
        ]);

        $items = $this->getJson('/api/v1/fraud/cases')->assertOk()->json('data.items');

        $this->assertCount(1, $items);
        $this->assertSame('cluster-a', $items[0]['cluster_id']);
        $this->assertStringContainsString('cluster:cluster-a', $items[0]['title']);
        $this->assertSame('wash loop', $items[0]['tag']);
    }

    public function test_a_case_whose_cluster_was_recomputed_away_is_not_shown(): void
    {
        Sanctum::actingAs($this->user());
        DB::table('an_alerts')->insert([
            'rule_key' => 'wash_loop', 'subject_type' => 'cluster', 'subject_id' => 'cluster-gone',
            'severity' => 'bad', 'title' => 'orphan', 'body' => null, 'facts' => json_encode([]),
            'dedupe_key' => 'k2', 'score_version' => 'baseline-v0',
        ]);

        $body = $this->getJson('/api/v1/fraud/cases')->assertOk()->json();

        $this->assertSame([], $body['data']['items']);
        $this->assertSame('no cluster has fired a rule yet', $body['meta']['notes']);
    }

    public function test_the_three_resources_are_live_in_the_registry(): void
    {
        $contract = json_decode((string) file_get_contents(config('memeos.contracts_path') . '/ui/v1/resources.json'), true);

        foreach (['analytics.budgets', 'analytics.insights', 'fraud.cases'] as $key) {
            $this->assertSame('live', $contract['resources'][$key]['status'], "{$key} must be live");
        }
    }

    public function test_a_guest_gets_nothing(): void
    {
        $this->getJson('/api/v1/analytics/budgets')->assertUnauthorized();
        $this->getJson('/api/v1/analytics/insights')->assertUnauthorized();
        $this->getJson('/api/v1/fraud/cases')->assertUnauthorized();
    }
}
