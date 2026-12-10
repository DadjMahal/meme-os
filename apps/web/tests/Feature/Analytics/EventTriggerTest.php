<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Domain\Analytics\AnalyticsTick;
use App\Domain\Analytics\EventTrigger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * AN-003 — an event starts analysis, and a burst of events starts it once.
 *
 * The task's acceptance is literally "100 events in the window -> one run". The debounce is not a timer this code
 * keeps: `RunPlanner` folds `now` into `floor(now / debounce_s) * debounce_s` and that bucket goes into the run's
 * dedupe key, so the second event in the same bucket loses the insert race. This test drives that path for real.
 */
final class EventTriggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_hundred_events_in_one_window_start_exactly_one_run(): void
    {
        $trigger = app(EventTrigger::class);
        // `wallet.score_recompute` listens for market.events.v1.swap with debounce_s = 300; pick a moment inside one
        // bucket and stay there, which is what a burst looks like.
        $now = 1_800_000_000 - (1_800_000_000 % 300) + 10;

        for ($i = 0; $i < 100; $i++) {
            $trigger->fire('market.events.v1.swap', $now + ($i % 5));
        }

        $this->assertSame(
            1,
            DB::table('analysis_runs')->where('job_key', 'wallet.score_recompute')->count(),
            'a burst inside one debounce bucket is one run',
        );
    }

    public function test_the_next_bucket_starts_the_next_run(): void
    {
        $trigger = app(EventTrigger::class);
        $now = 1_800_000_000 - (1_800_000_000 % 300);

        $trigger->fire('market.events.v1.swap', $now + 1);
        // The first run is still `running` (a python job waits for its result), and the overlap rule is separate and
        // correct. Finishing it is what a real worker would do before the next bucket arrives.
        DB::table('analysis_runs')->where('job_key', 'wallet.score_recompute')->update(['status' => 'succeeded']);

        $trigger->fire('market.events.v1.swap', $now + 300 + 1);

        $runs = DB::table('analysis_runs')->where('job_key', 'wallet.score_recompute')->pluck('dedupe_key');
        $this->assertCount(2, $runs, 'a new bucket is a new run');
        $this->assertNotSame($runs[0], $runs[1], 'the two buckets have different dedupe keys');
    }

    public function test_a_subject_no_job_listens_to_starts_nothing(): void
    {
        $before = DB::table('analysis_runs')->count();

        $reacted = app(EventTrigger::class)->fire('market.events.v1.someone_elses_subject', 1_800_000_000);

        $this->assertSame([], $reacted, 'no job reacts, so nothing is reported');
        $this->assertSame($before, DB::table('analysis_runs')->count());
    }

    /**
     * The bus publishes `sim.evt.v1.<run_id>.completed`, while the catalog declares `sim.evt.v1.completed` — the
     * shape, not one run's address. Before the id segment was dropped, no sim completion could ever start the
     * performance analyst, and nothing failed loudly: the job simply never ran.
     */
    public function test_a_sim_completion_carries_its_run_id_and_still_starts_the_listener(): void
    {
        $now = 1_800_000_000 - (1_800_000_000 % 60) + 1;

        $reacted = app(EventTrigger::class)->fire('sim.evt.v1.8f14e45f-ceea-467f-a8b1-1d0f5a0a1e11.completed', $now);

        $this->assertSame('sim.evt.v1.completed', EventTrigger::canonical('sim.evt.v1.8f14e45f-ceea-467f-a8b1-1d0f5a0a1e11.completed'));
        $this->assertSame('market.events.v1.swap', EventTrigger::canonical('market.events.v1.swap'), 'a plain subject is untouched');
        $this->assertSame('research.result.v1.baseline', EventTrigger::canonical('research.result.v1.baseline'));

        $this->assertSame('agent.performance_analyst', $reacted[0]['job'] ?? null, 'the run-id subject reaches the job that listens for it');
        $this->assertSame('event', $reacted[0]['decision']['trigger']);
        $this->assertSame(1, DB::table('analysis_runs')->where('job_key', 'agent.performance_analyst')->count());
    }

    public function test_a_burst_of_sim_completions_in_one_bucket_is_still_one_run(): void
    {
        $now = 1_800_000_000 - (1_800_000_000 % 60);

        for ($i = 0; $i < 10; $i++) {
            app(EventTrigger::class)->fire('sim.evt.v1.run-'.$i.'.completed', $now + ($i % 5));
        }

        $this->assertSame(1, DB::table('analysis_runs')->where('job_key', 'agent.performance_analyst')->count());
    }

    public function test_a_disabled_job_is_not_started_by_an_event(): void
    {
        DB::table('analysis_job_states')->insert(['job_key' => 'wallet.score_recompute', 'paused' => true]);

        app(EventTrigger::class)->fire('market.events.v1.swap', 1_800_000_100);

        $reacted = app(AnalyticsTick::class)->run(1_800_000_400, ['type' => 'event', 'subject' => 'market.events.v1.swap']);
        $wallet = collect($reacted)->firstWhere('job', 'wallet.score_recompute');

        $this->assertSame('paused', $wallet['decision']['reason'], 'a paused job is not woken by an event');
    }
}
