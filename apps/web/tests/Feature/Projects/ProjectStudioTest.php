<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Domain\Identity\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PJ-001 / PJ-002 — Project Studio.
 *
 * The two assertions that matter: readiness is derived from the checklist (a project with no checklist has NO
 * readiness, not 0 %), and every change to a checklist item lands in the audit trail. The studio must also stay
 * incapable of launching anything — which is why there is no endpoint here that could.
 */
final class ProjectStudioTest extends TestCase
{
    use RefreshDatabase;

    private function user(Role $role = Role::StrategyEditor): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    /** @param list<array<string,mixed>> $checklist */
    private function createProject(User $actor, string $key = 'moon-cat', array $checklist = []): void
    {
        Sanctum::actingAs($actor);
        $this->postJson('/api/v1/projects', [
            'key' => $key,
            'name' => ucfirst($key),
            'checklist' => $checklist,
        ])->assertCreated();
    }

    public function test_a_project_is_listed_with_readiness_derived_from_its_checklist(): void
    {
        $analyst = $this->user();
        $this->createProject($analyst, 'moon-cat', [
            ['item_key' => 'narrative', 'title' => 'Narrative & brand'],
            ['item_key' => 'legal', 'title' => 'Legal review', 'severity' => 'bad'],
        ]);

        $rows = $this->getJson('/api/v1/projects')->assertOk()->json('data.rows');

        $this->assertCount(1, $rows);
        $this->assertSame('project:moon-cat', $rows[0]['project']);
        $this->assertSame('0', $rows[0]['readiness'], 'nothing is done yet, so readiness is a real 0');
        $this->assertSame('0/2', $rows[0]['checklist']);
    }

    public function test_a_project_with_no_checklist_has_no_readiness_rather_than_zero(): void
    {
        $this->createProject($this->user(), 'empty-plan');

        $row = $this->getJson('/api/v1/projects')->assertOk()->json('data.rows.0');

        $this->assertNull($row['readiness'], 'nothing has been planned: that is unknown, not 0 %');
        $this->assertNull($row['checklist']);
    }

    public function test_readyness_follows_the_items_that_are_done(): void
    {
        $analyst = $this->user();
        $this->createProject($analyst, 'moon-cat', [
            ['item_key' => 'narrative', 'title' => 'Narrative'],
            ['item_key' => 'legal', 'title' => 'Legal', 'severity' => 'bad'],
        ]);

        $this->patchJson('/api/v1/projects/moon-cat/checklist/narrative', ['state' => 'done'])->assertOk();

        $row = $this->getJson('/api/v1/projects')->assertOk()->json('data.rows.0');
        $this->assertSame('50', $row['readiness']);
        $this->assertSame('1/2', $row['checklist']);
    }

    public function test_the_checklist_is_live_and_names_the_blocking_state(): void
    {
        $analyst = $this->user();
        $this->createProject($analyst, 'moon-cat', [
            ['item_key' => 'legal', 'title' => 'Legal review', 'body' => 'required before launch', 'severity' => 'bad'],
        ]);

        $body = $this->getJson('/api/v1/projects/moon-cat/launch-checklist')->assertOk()->json();

        $this->assertSame('live', $body['meta']['source']);
        $this->assertSame('Legal review', $body['data']['items'][0]['title']);
        $this->assertSame('todo', $body['data']['items'][0]['tag']);
        $this->assertSame('bad', $body['data']['items'][0]['severity']);
        $this->assertNull($body['data']['items'][0]['at'], 'a todo item has no completion time');
    }

    public function test_marking_an_item_done_records_the_time_and_an_audit_row(): void
    {
        $analyst = $this->user();
        $this->createProject($analyst, 'moon-cat', [['item_key' => 'legal', 'title' => 'Legal']]);

        $this->patchJson('/api/v1/projects/moon-cat/checklist/legal', ['state' => 'done'])->assertOk();

        $item = DB::table('project_checklist_items')->where('item_key', 'legal')->first();
        $this->assertSame('done', $item->state);
        $this->assertNotNull($item->done_at);

        $this->assertSame(1, DB::table('audit_events')->where('action', 'project.checklist_item_changed')->count());
    }

    public function test_reopening_an_item_clears_the_completion_time(): void
    {
        $analyst = $this->user();
        $this->createProject($analyst, 'moon-cat', [['item_key' => 'legal', 'title' => 'Legal']]);

        $this->patchJson('/api/v1/projects/moon-cat/checklist/legal', ['state' => 'done'])->assertOk();
        $this->patchJson('/api/v1/projects/moon-cat/checklist/legal', ['state' => 'todo'])->assertOk();

        $item = DB::table('project_checklist_items')->where('item_key', 'legal')->first();
        $this->assertSame('todo', $item->state);
        $this->assertNull($item->done_at, 'an item that is no longer done has no completion time');
    }

    public function test_creating_and_editing_a_project_is_audited(): void
    {
        $analyst = $this->user();
        $this->createProject($analyst, 'moon-cat');

        $this->patchJson('/api/v1/projects/moon-cat', ['stage' => 'launch_ready'])->assertOk();

        $this->assertSame(1, DB::table('audit_events')->where('action', 'project.created')->count());
        $this->assertSame(1, DB::table('audit_events')->where('action', 'project.updated')->count());
        $this->assertSame('launch_ready', DB::table('projects')->where('key', 'moon-cat')->value('stage'));
    }

    public function test_a_viewer_may_read_but_not_write(): void
    {
        $analyst = $this->user();
        $this->createProject($analyst, 'moon-cat', [['item_key' => 'legal', 'title' => 'Legal']]);

        Sanctum::actingAs($this->user(Role::Viewer));
        $this->getJson('/api/v1/projects')->assertOk();
        $this->getJson('/api/v1/projects/moon-cat/launch-checklist')->assertOk();
        $this->postJson('/api/v1/projects', ['key' => 'nope', 'name' => 'Nope'])->assertForbidden();
        $this->patchJson('/api/v1/projects/moon-cat/checklist/legal', ['state' => 'done'])->assertForbidden();
    }

    public function test_unknown_project_and_item_are_404_not_500(): void
    {
        Sanctum::actingAs($this->user());

        // The reader answers an empty list for an unknown project (a reader never fails); the writer 404s.
        $body = $this->getJson('/api/v1/projects/nope/launch-checklist')->assertOk()->json();
        $this->assertSame([], $body['data']['items']);
        $this->assertSame('no project with key nope', $body['meta']['notes']);
        $this->patchJson('/api/v1/projects/nope/checklist/legal', ['state' => 'done'])->assertNotFound();
    }

    public function test_the_studio_exposes_no_endpoint_that_could_launch_anything(): void
    {
        // A launch would be a state change on a chain. This controller has no such path, and the route list proves
        // it: every project route is either a read or an edit of our own note.
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(static fn ($route): bool => str_starts_with($route->uri(), 'api/v1/projects'))
            ->map(static fn ($route): string => implode(',', $route->methods()) . ' ' . $route->uri())
            ->values()
            ->all();

        $this->assertSame([
            'GET,HEAD api/v1/projects',
            'GET,HEAD api/v1/projects/{project}/launch-checklist',
            'PATCH api/v1/projects/{project}',
            'PATCH api/v1/projects/{project}/checklist/{item}',
            'POST api/v1/projects',
        ], $this->sorted($routes));
    }

    /** @param list<string> $routes @return list<string> */
    private function sorted(array $routes): array
    {
        usort($routes, static fn (string $a, string $b): int => strcmp($a, $b));

        return $routes;
    }

    public function test_both_resources_are_live_in_the_registry(): void
    {
        $contract = json_decode((string) file_get_contents(config('memeos.contracts_path') . '/ui/v1/resources.json'), true);

        foreach (['projects.list', 'projects.launch_checklist'] as $key) {
            $this->assertSame('live', $contract['resources'][$key]['status'], "{$key} must be live");
        }
    }
}
