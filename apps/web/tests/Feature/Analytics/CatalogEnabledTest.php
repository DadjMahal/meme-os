<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Domain\Analytics\JobCatalog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * AN-041 — 12 of 13 catalog jobs are on, and the thirteenth says why it is off.
 *
 * The acceptance for this task is a run log, which a unit test cannot reproduce; what a test can pin down is the
 * property that made the log meaningful in the first place: no job is enabled without a trigger and an executor, and
 * the one disabled job carries a reason that is visible to the person reading the Analytics screen.
 */
final class CatalogEnabledTest extends TestCase
{
    // These tests create users. Without a database reset those rows survive into every later test
    // in the same run, and DemoAccountsTest (which counts accounts) then sees 7 instead of 5.
    use RefreshDatabase;

    private function catalog(): array
    {
        $path = config('memeos.contracts_path').'/analytics/v1/jobs.json';
        $this->assertFileExists($path, 'the analytics catalog is missing');

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_twelve_of_thirteen_jobs_are_enabled(): void
    {
        $jobs = $this->catalog()['jobs'];
        $enabled = array_values(array_filter($jobs, static fn (array $j): bool => $j['enabled'] === true));

        $this->assertCount(13, $jobs);
        $this->assertCount(12, $enabled, 'AN-041 turns on 12 of 13');

        $off = array_values(array_filter($jobs, static fn (array $j): bool => $j['enabled'] !== true));
        $this->assertSame(['sim.calibration_check'], array_column($off, 'key'), 'the only job left off is the calibration check');
    }

    public function test_the_disabled_job_says_why_it_is_disabled(): void
    {
        $off = collect($this->catalog()['jobs'])->firstWhere('key', 'sim.calibration_check');

        $this->assertFalse($off['enabled']);
        $this->assertArrayHasKey('disabled_reason', $off, 'a job that is off must record the reason in the catalog');
        $this->assertStringContainsString('real execution quotes', (string) $off['disabled_reason']);
        $this->assertNotSame('', trim((string) $off['disabled_reason']));
    }

    public function test_every_enabled_job_has_a_trigger_and_an_executor(): void
    {
        $known = array_keys($this->catalog()['executors']);

        foreach ($this->catalog()['jobs'] as $job) {
            if ($job['enabled'] !== true) {
                continue;
            }
            $this->assertContains($job['executor'], $known, "{$job['key']} names an executor that does not exist");
            $this->assertNotEmpty($job['triggers'], "{$job['key']} has no trigger, so nothing could ever start it");
        }
    }

    public function test_each_agent_job_names_an_ai_task_key(): void
    {
        foreach ($this->catalog()['jobs'] as $job) {
            if ($job['executor'] !== 'ai_agent') {
                continue;
            }
            // Without a task key the router has nothing to route: the run would fail with `not_configured` and the
            // agent could never produce an insight, however enabled the job looks.
            $this->assertArrayHasKey('ai_task_key', $job, "{$job['key']} is an agent but names no task key");
            $this->assertNotSame('', (string) $job['ai_task_key']);
        }
    }

    public function test_the_jobs_endpoint_shows_the_reason_instead_of_a_bare_state(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'analyst']));

        $rows = collect($this->getJson('/api/v1/analytics/jobs')->assertOk()->json('data.rows'));
        $calibration = $rows->firstWhere('job', 'sim.calibration_check');

        $this->assertNotNull($calibration, 'the disabled job is still listed: the screen must show that it exists');
        $this->assertStringStartsWith('off:', (string) $calibration['state'], 'the state must carry the reason, not just "not built"');
        $this->assertStringContainsString('real execution quotes', (string) $calibration['state']);
    }

    public function test_one_job_can_be_read_on_its_own(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'analyst']));

        $body = $this->getJson('/api/v1/analytics/jobs/sim.calibration_check')->assertOk()->json('data');

        $this->assertFalse($body['enabled']);
        $this->assertStringContainsString('real execution quotes', (string) $body['disabled_reason']);

        $this->getJson('/api/v1/analytics/jobs/no.such.job')->assertNotFound();
    }

    public function test_a_guest_cannot_read_the_catalog(): void
    {
        $this->getJson('/api/v1/analytics/jobs')->assertUnauthorized();
        $this->getJson('/api/v1/analytics/jobs/sim.calibration_check')->assertUnauthorized();
    }

    public function test_the_catalog_is_the_only_source_of_job_keys(): void
    {
        // A key that appears in the catalogue must be the only place a job is defined; the reader applies defaults
        // rather than holding a second list. This guards against the class of bug where a job exists in code but
        // never in the catalog (or the reverse) and silently never runs.
        $catalog = $this->catalog();
        $fromFile = array_column($catalog['jobs'], 'key');
        $viaReader = array_keys(app(JobCatalog::class)->all());

        $this->assertSame($fromFile, $viaReader);
    }
}
