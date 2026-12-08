<?php

declare(strict_types=1);

namespace Tests\Feature\Simulations;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Task W-033 (ADR-0023): the bus is the fast path, the reaper is the safety net.
 * A run with no terminal event must be closed as failed/deadline_exceeded after the deadline,
 * and a healthy run must be left alone.
 */
final class SimReaperTest extends TestCase
{
    use RefreshDatabase;

    private function seedRun(string $status, int $ageSeconds): string
    {
        $id = (string) Str::uuid();
        DB::table('simulation_runs')->insert([
            'id' => $id,
            'mode' => 'sample',
            'status' => $status,
            'environment' => 'paper',
            'dataset_ref' => 'fixtures/sample.json',
            'correlation_id' => (string) Str::uuid(),
            'config' => json_encode(['seed' => 1]),
            'budget_grid' => json_encode([]),
            'requested_by' => User::factory()->create()->id,
            'created_at' => now()->subSeconds($ageSeconds),
            'updated_at' => now()->subSeconds($ageSeconds),
        ]);

        return $id;
    }

    public function test_reaper_closes_a_run_past_its_deadline(): void
    {
        config(['memeos.simulation_deadline_s' => 60]);
        $stale = $this->seedRun('running', 120);

        $this->artisan('sim:reap')->assertExitCode(0);

        $row = DB::table('simulation_runs')->where('id', $stale)->first();
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('deadline_exceeded', (string) $row->summary);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'simulation.deadline_exceeded',
            'entity_id' => $stale,
        ]);
    }

    public function test_reaper_leaves_a_fresh_run_alone(): void
    {
        config(['memeos.simulation_deadline_s' => 900]);
        $fresh = $this->seedRun('queued', 5);

        $this->artisan('sim:reap')->assertExitCode(0);

        $this->assertSame('queued', DB::table('simulation_runs')->where('id', $fresh)->value('status'));
    }

    public function test_dry_run_changes_nothing(): void
    {
        config(['memeos.simulation_deadline_s' => 60]);
        $stale = $this->seedRun('accepted', 600);

        $this->artisan('sim:reap', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame('accepted', DB::table('simulation_runs')->where('id', $stale)->value('status'));
    }
}
