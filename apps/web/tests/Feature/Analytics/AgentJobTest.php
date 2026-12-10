<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Domain\Analytics\Agents\NumericGrounding;
use App\Domain\Analytics\JobCatalog;
use App\Domain\Analytics\Jobs\RunAnalysisJob;
use Database\Seeders\AiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AN-021 — an `ai_agent` job runs end to end on the stub provider.
 *
 * What is being proved is the shape of the loop, not the prose: facts are computed by code, the agent sees only those
 * facts, the answer that survives the gate becomes an `insights` row with the model that wrote it, and a refusal
 * becomes a `rejected` run with the reason kept.
 */
final class AgentJobTest extends TestCase
{
    use RefreshDatabase;

    private function dispatch(string $jobKey): string
    {
        $runId = (string) Str::uuid();
        DB::table('analysis_runs')->insert([
            'id' => $runId,
            'job_key' => $jobKey,
            'trigger' => 'schedule',
            'dedupe_key' => $jobKey . ':schedule:0:' . time(),
            'window_start_s' => time() - 60,
            'window_end_s' => time(),
            'missed_windows' => 0,
            'executor' => 'ai_agent',
            'status' => 'claimed',
            'correlation_id' => (string) Str::uuid(),
            'claimed_at_s' => time(),
        ]);

        (new RunAnalysisJob($runId))->handle(
            app(JobCatalog::class),
            app(\App\Domain\Analytics\RunLedger::class),
            app(\App\Domain\Shared\Bus\Outbox::class),
            app(\App\Domain\Shared\RequestContext::class),
        );

        return $runId;
    }

    public function test_a_wallet_agent_run_writes_a_grounded_insight_naming_the_stub(): void
    {
        Http::fake();
        (new AiCatalogSeeder())->run();
        DB::table('an_metrics')->insert([
            'subject_type' => 'wallet', 'subject_id' => 'wallet:a', 'metric' => 'trades', 'value' => 3,
            'scale' => 'count', 'window_start_s' => 0, 'window_end_s' => 1,
            'components' => json_encode([]), 'score_version' => 'baseline-v0',
        ]);

        $runId = $this->dispatch('agent.wallet_analyst');

        $this->assertSame('succeeded', DB::table('analysis_runs')->where('id', $runId)->value('status'));
        Http::assertNothingSent();

        $insight = DB::table('insights')->where('run_id', $runId)->first();
        $this->assertNotNull($insight, 'a successful agent run must leave an insight');
        $this->assertSame('ai_interpretation', $insight->kind);
        $this->assertSame('local-stub/stub-1', $insight->model_ref, 'the reference names the candidate that answered');

        // The facts the agent was allowed to see are stored with the text: that is the evidence trail.
        $facts = json_decode((string) $insight->facts, true);
        $this->assertArrayHasKey('wallets.tracked', $facts);
        $this->assertSame([], NumericGrounding::ungrounded((string) $insight->title . "\n" . (string) $insight->body, $facts));
    }

    public function test_the_fact_sheet_for_a_wallet_agent_holds_no_foreign_facts(): void
    {
        (new AiCatalogSeeder())->run();
        $job = app(JobCatalog::class)->find('agent.wallet_analyst');

        $facts = app(\App\Domain\Analytics\Agents\FactSheet::class)->build($job, time() - 60, time());

        $this->assertSame(['wallets.tracked', 'wallets.scored', 'wallets.alerting'], array_keys($facts));
        foreach (array_keys($facts) as $key) {
            $this->assertStringStartsWith('wallets.', $key, 'a wallet agent must not receive market-wide facts');
        }
    }

    public function test_an_agent_job_without_a_route_fails_the_run_instead_of_crashing(): void
    {
        // No seeder: `agent.wallet_analyst` has no route, so the router answers NotConfigured.
        $this->dispatch('agent.wallet_analyst');

        $run = DB::table('analysis_runs')->where('job_key', 'agent.wallet_analyst')->first();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('ai_unavailable', (string) $run->error);
    }

    public function test_the_agent_jobs_are_enabled_in_the_catalog(): void
    {
        $catalog = app(JobCatalog::class);
        foreach (['agent.market_analyst', 'agent.wallet_analyst', 'agent.token_analyst', 'agent.fraud_analyst', 'agent.strategy_researcher', 'agent.performance_analyst'] as $key) {
            $this->assertTrue($catalog->find($key)['enabled'], "{$key} must be enabled to reach 12 of 13 (AN-041)");
        }
    }
}
