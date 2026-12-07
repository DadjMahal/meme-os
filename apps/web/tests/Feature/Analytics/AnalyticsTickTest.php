<?php

namespace Tests\Feature\Analytics;

use App\Domain\Identity\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Task W-002, items 7 and 8.
 *
 * 7. `analytics:tick` claims exactly one `analysis_runs` row per (job, trigger, window) for
 *    `ops.outbox_backlog`, a second tick in the same window adds nothing, `--dry-run` writes nothing
 *    and the run ends `succeeded` (QUEUE_CONNECTION=sync in tests, so the handler really runs).
 * 8. `live.approve` is denied even to the administrator while the code-level flag is false.
 */
final class AnalyticsTickTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_run_per_window_the_second_tick_adds_nothing_and_the_run_succeeds(): void
    {
        $this->artisan('analytics:tick')->assertSuccessful();

        $runs = DB::table('analysis_runs')->where('job_key', 'ops.outbox_backlog')->get();
        $this->assertCount(1, $runs, 'exactly one analysis_runs row per window');
        $run = $runs->first();
        $this->assertSame('schedule', $run->trigger);
        $this->assertSame('succeeded', $run->status);
        $this->assertNotNull($run->finished_at_s);
        $this->assertNotNull($run->metrics, 'the handler output is stored as metrics');
        $this->assertSame('laravel', $run->executor);

        $metrics = json_decode((string) $run->metrics, true, 32, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('pending', $metrics);
        $this->assertArrayHasKey('failed', $metrics);

        // Same window, second tick: the dedupe_key makes it a no-op.
        $this->artisan('analytics:tick')->assertSuccessful();
        $this->assertSame(1, DB::table('analysis_runs')->where('job_key', 'ops.outbox_backlog')->count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('analytics:tick', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('analysis_runs')->count());
        $this->assertSame(0, DB::table('analysis_job_states')->count());
    }

    public function test_live_approve_is_denied_even_to_the_administrator(): void
    {
        $this->assertFalse(config('memeos.live_execution.enabled'), 'live execution must stay a literal false');

        foreach (['administrator', 'operator', 'analyst', 'viewer'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->assertTrue(
                Gate::forUser($user)->denies('live.approve'),
                "live.approve must be denied for {$role} while live_execution.enabled is false"
            );
        }

        $this->assertSame(Role::Administrator, Role::from('administrator'));
    }
}
