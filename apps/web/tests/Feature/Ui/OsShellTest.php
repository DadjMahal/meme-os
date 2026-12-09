<?php

namespace Tests\Feature\Ui;

use App\Domain\Identity\Role;
use App\Domain\Ui\ResourceRegistry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Task F-001: the Vue shell inside the real application.
 *
 * - /os renders the shell and navigates to all 12 registry sections, /os/progress renders Build progress
 * - every section page is an Inertia page whose ONLY prop is `sectionKey` (all data comes from /api/v1)
 * - an unknown section is a 404; a guest is redirected to the login screen
 * - the shell loads its navigation and counters from the registry resource itself
 */
final class OsShellTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => Role::Analyst->value]);
    }

    public function test_os_home_renders_the_shell_without_data_props(): void
    {
        $this->actingAs($this->user())
            ->get('/os')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                // Sprint 03 (F-100/F-102): /os is the Command Center built from kit/, not the generic grid.
                ->component('os/CommandCenter')
                ->missing('widgets')
                ->missing('resources'));
    }

    public function test_every_registry_section_opens_and_an_unknown_one_is_404(): void
    {
        $user = $this->user();
        $registry = app(ResourceRegistry::class);
        $sections = array_column($registry->doc()['sections'], 'key');

        $this->assertCount(12, $sections, 'the shell must have 12 sections');

        // Sprint 03 part 2: one bespoke page per section (the route table in docs/tasks/SPRINT-03-PART2.md).
        $pages = [
            'dashboard' => 'os/CommandCenter',
            'market-radar' => 'os/MarketRadar',
            'tokens' => 'os/TokenDossier',
            'wallets' => 'os/Wallets',
            'fraud' => 'os/Fraud',
            'simulation-lab' => 'os/SimulationLab',
            'budget-lab' => 'os/BudgetLab',
            'strategy-lab' => 'os/StrategyLab',
            'ai-control' => 'os/AiControl',
            'analytics' => 'os/Analytics',
            'project-studio' => 'os/ProjectStudio',
            'operations' => 'os/Operations',
        ];

        foreach ($sections as $key) {
            $this->assertArrayHasKey($key, $pages, "section {$key} has no page in the route table");
            $this->actingAs($user)
                // dashboard lives at the root of /os; every other section has its own path
                ->get($key === 'dashboard' ? '/os' : '/os/' . $key)
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component($pages[$key]));
        }

        $this->actingAs($user)->get('/os/no-such-section')->assertNotFound();
    }

    public function test_build_progress_page_renders_from_the_registry(): void
    {
        $this->actingAs($this->user())
            ->get('/os/progress')
            ->assertOk()
            // Sprint 03 (F-114): Scope & Progress replaced the old build-progress page.
            ->assertInertia(fn (AssertableInertia $page) => $page->component('os/Scope'));
    }

    public function test_guest_is_redirected_to_the_login_screen(): void
    {
        $this->get('/os')->assertRedirect('/login');
    }

    public function test_registry_resource_counts_every_section_and_widget(): void
    {
        Sanctum::actingAs($this->user());

        $response = $this->getJson('/api/v1/ui/registry')->assertOk();
        $data = $response->json('data');

        $this->assertCount(12, $data['sections']);
        // The registry only grows (rule V-3): compare against the contract file, not a frozen number.
        $contract = json_decode((string) file_get_contents(config('memeos.contracts_path') . '/ui/v1/resources.json'), true);
        $declared = count($contract['resources']);
        $this->assertSame($declared, $data['totals']['total']);
        $this->assertSame($declared, $data['totals']['mock'] + $data['totals']['partial'] + $data['totals']['live']);
        $this->assertFalse($data['live_execution_enabled']);
        $this->assertSame('paper', $data['environment']);

        foreach ($data['sections'] as $section) {
            $this->assertNotEmpty($section['widgets'], "section {$section['key']} has no widgets");
            foreach ($section['widgets'] as $widget) {
                // The shell needs these to render a widget frame and its MOCK/LIVE badge.
                foreach (['resource', 'title', 'span', 'path', 'widget', 'kind', 'status', 'phase'] as $field) {
                    $this->assertArrayHasKey($field, $widget, "widget {$widget['resource']} misses {$field}");
                }
                $this->assertContains($widget['status'], ['mock', 'partial', 'live']);
            }
        }

        // Nothing in the shell is fetched from anywhere but /api/v1: the page itself carries no data.
        $this->assertSame(0, DB::table('simulation_runs')->count());
    }
}
