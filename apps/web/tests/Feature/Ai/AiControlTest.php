<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Domain\AI\Adapters\LocalStubAdapter;
use App\Domain\AI\Contracts\AdapterFactory;
use App\Domain\AI\DataClassification;
use App\Domain\AI\Dto\AiRequest;
use App\Domain\AI\TaskRouter;
use App\Domain\Identity\Role;
use App\Models\User;
use Database\Seeders\AiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Block A — A-010, A-003, A-004, A-005, A-006.
 *
 * The two tests that matter most here are the A-010 ones: the stub must be **deterministic** (same facts in, same
 * bytes out) and it must make **no network call at all** — asserted with `Http::assertNothingSent()` rather than by
 * reading the code.
 */
final class AiControlTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string,mixed> $facts */
    private function ask(array $facts): string
    {
        $response = app(TaskRouter::class)->run(
            'wallet.research',
            [
                ['role' => 'system', 'content' => 'probe'],
                ['role' => 'user', 'content' => (string) json_encode(['facts' => $facts])],
            ],
            DataClassification::Internal,
        );

        return $response->content;
    }

    private function seedCatalog(): void
    {
        (new AiCatalogSeeder())->run();
    }

    private function user(Role $role): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    public function test_the_stub_is_deterministic_and_opens_no_socket(): void
    {
        Http::fake();
        $this->seedCatalog();

        $facts = ['wallet.trades' => 42, 'wallet.pnl_sol' => '1.25'];
        $first = $this->ask($facts);
        $second = $this->ask($facts);

        $this->assertSame($first, $second, 'same facts must give the same bytes');
        Http::assertNothingSent();

        $decoded = json_decode($first, true, 16, JSON_THROW_ON_ERROR);
        $this->assertStringStartsWith('STUB —', $decoded['title']);
        $this->assertSame(['wallet.trades', 'wallet.pnl_sol'], $decoded['cited_fact_ids']);
        $this->assertStringContainsString('42', $decoded['body'], 'a cited number appears verbatim');
    }

    public function test_the_router_records_a_metadata_only_usage_row(): void
    {
        $this->seedCatalog();
        $this->ask(['wallet.trades' => 7]);

        $row = DB::table('ai_requests')->first();
        $this->assertSame('wallet.research', $row->task_key);
        $this->assertSame('local-stub', $row->provider_key);
        $this->assertSame('ok', $row->status);
        $this->assertNull($row->cost_usd, 'a free stub has no cost, not a zero cost');
    }

    public function test_models_are_listed_without_a_secret_reference(): void
    {
        $this->seedCatalog();
        Sanctum::actingAs($this->user(Role::Analyst));

        $body = $this->getJson('/api/v1/ai/models')->assertOk()->json();

        $this->assertSame('live', $body['meta']['source']);
        $row = $body['data']['rows'][0];
        $this->assertSame('local-stub', $row['provider']);
        $this->assertSame('none', $row['key'], 'the stub has no key; the reference is never printed');
        $this->assertStringNotContainsString('secret', strtolower((string) json_encode($body['data'])));
    }

    public function test_a_route_can_be_changed_by_an_administrator_and_is_audited(): void
    {
        $this->seedCatalog();
        $admin = $this->user(Role::Administrator);
        Sanctum::actingAs($admin);

        // Rows come back ordered by task key, so the test looks the row up instead of trusting an index.
        $before = collect($this->getJson('/api/v1/ai/task-routes')->assertOk()->json('data.rows'))
            ->firstWhere('task', 'wallet.research');
        $this->assertNotNull($before, 'the wallet.research route is seeded');
        $this->assertSame('yes', $before['enabled']);

        $this->putJson('/api/v1/ai/task-routes/wallet.research', ['enabled' => false, 'timeout_ms' => 9000])
            ->assertOk();

        $after = collect($this->getJson('/api/v1/ai/task-routes')->assertOk()->json('data.rows'))
            ->firstWhere('task', 'wallet.research');
        $this->assertSame('no', $after['enabled']);
        $this->assertSame('9000 ms', $after['timeout']);

        $this->assertSame(1, DB::table('audit_events')->where('action', 'ai.task_route_changed')->count());
    }

    public function test_an_analyst_may_not_change_a_route(): void
    {
        $this->seedCatalog();
        Sanctum::actingAs($this->user(Role::Analyst));

        $this->putJson('/api/v1/ai/task-routes/wallet.research', ['enabled' => false])->assertForbidden();
    }

    public function test_testing_a_provider_marks_it_healthy_and_audits_the_result(): void
    {
        Http::fake();
        $this->seedCatalog();
        Sanctum::actingAs($this->user(Role::Administrator));

        $body = $this->postJson('/api/v1/ai/providers/local-stub/test')->assertOk()->json('data');

        $this->assertTrue($body['ok']);
        $this->assertStringContainsString('STUB', $body['detail']);
        Http::assertNothingSent();

        $this->assertSame('ok', DB::table('ai_providers')->where('key', 'local-stub')->value('health_state'));
        $this->assertSame(1, DB::table('audit_events')->where('action', 'ai.provider_tested')->count());
    }

    public function test_testing_an_unknown_provider_is_a_404(): void
    {
        Sanctum::actingAs($this->user(Role::Administrator));

        $this->postJson('/api/v1/ai/providers/nope/test')->assertNotFound();
    }

    public function test_usage_is_zero_counters_with_a_null_cost_before_any_call(): void
    {
        Sanctum::actingAs($this->user(Role::Analyst));

        $tiles = collect($this->getJson('/api/v1/ai/usage')->assertOk()->json('data.tiles'))->keyBy('label');

        $this->assertSame('0', $tiles['Requests today']['value'], 'a counter with no requests is a real 0');
        $this->assertNull($tiles['Cost today']['value'], 'cost stays unknown: no priced provider exists');
        $this->assertNull($tiles['Avg latency']['value']);
    }

    public function test_usage_counts_after_a_call(): void
    {
        $this->seedCatalog();
        $this->ask(['wallet.trades' => 3]);

        Sanctum::actingAs($this->user(Role::Analyst));
        $tiles = collect($this->getJson('/api/v1/ai/usage')->assertOk()->json('data.tiles'))->keyBy('label');

        $this->assertSame('1', $tiles['Requests today']['value']);
        $this->assertSame('0', $tiles['Errors today']['value']);
        $this->assertGreaterThan(0, (int) $tiles['Tokens today']['value']);
    }

    public function test_the_stub_is_the_only_seeded_provider(): void
    {
        $this->seedCatalog();

        $this->assertSame(['local-stub'], DB::table('ai_providers')->pluck('key')->all());
        $this->assertNull(DB::table('ai_providers')->where('key', 'local-stub')->value('secret_ref'));
        $this->assertCount(6, DB::table('ai_task_routes')->get());
        $this->assertSame(LocalStubAdapter::MODEL_ID, DB::table('ai_models')->value('model_id'));
    }

    public function test_the_factory_refuses_an_unknown_provider_instead_of_falling_back_to_a_stub(): void
    {
        $this->seedCatalog();

        $this->expectException(\App\Domain\AI\AiProviderException::class);
        app(AdapterFactory::class)->forProvider('not-configured');
    }
}
