<?php

declare(strict_types=1);

namespace Tests\Feature\Strategies;

use App\Domain\Identity\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * W-022 — `strategies.list` live and `POST /strategies/{id}/versions`.
 *
 * The immutability test is the important one: there is no update endpoint, and re-posting the SAME config returns
 * the version that already exists instead of appending a duplicate (a second identical row would make the history
 * claim two changes that never happened).
 */
final class StrategyVersionsTest extends TestCase
{
    use RefreshDatabase;

    private function user(Role $role): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    /** @param array<string,mixed> $config */
    private function strategy(User $author, string $key = 'mirror-copy', array $config = ['engine' => 'replay-v1']): string
    {
        $id = (string) Str::uuid();
        DB::table('strategies')->insert([
            'id' => $id,
            'key' => $key,
            'name' => ucfirst($key),
            'class' => 'wallet_copy',
            'description' => null,
            'author_id' => $author->id,
        ]);
        DB::table('strategy_versions')->insert([
            'id' => (string) Str::uuid(),
            'strategy_id' => $id,
            'version' => 1,
            'config' => json_encode($config),
            'config_hash' => hash('sha256', json_encode($config)),
            'stage' => 'paper',
            'created_by' => $author->id,
            'created_at' => '2026-12-01 09:00:00.000000+00',
        ]);

        return $id;
    }

    public function test_the_list_returns_the_newest_version_of_every_strategy(): void
    {
        $analyst = $this->user(Role::Analyst);
        $id = $this->strategy($analyst);

        // A second version exists but is older in `created_at`; the number decides, not the timestamp.
        DB::table('strategy_versions')->insert([
            'id' => (string) Str::uuid(),
            'strategy_id' => $id,
            'version' => 2,
            'config' => json_encode(['engine' => 'replay-v2']),
            'config_hash' => hash('sha256', 'v2'),
            'stage' => 'paper',
            'created_by' => $analyst->id,
            'created_at' => '2026-12-05 09:00:00.000000+00',
        ]);

        Sanctum::actingAs($analyst);
        $body = $this->getJson('/api/v1/strategies')->assertOk()->json();

        $this->assertSame('live', $body['meta']['source']);
        $this->assertSame('strategies.list', $body['meta']['resource']);
        $this->assertCount(1, $body['data']['rows']);
        $this->assertSame('v2', $body['data']['rows'][0]['version']);
        $this->assertSame('paper', $body['data']['rows'][0]['stage']);
        $this->assertSame('wallet_copy', $body['data']['rows'][0]['class']);
    }

    public function test_an_empty_registry_answers_an_empty_table(): void
    {
        Sanctum::actingAs($this->user(Role::Analyst));

        $body = $this->getJson('/api/v1/strategies')->assertOk()->json();

        $this->assertSame([], $body['data']['rows']);
        $this->assertCount(5, $body['data']['columns']);
    }

    public function test_a_new_version_is_appended_with_the_next_number_and_audited(): void
    {
        $editor = $this->user(Role::StrategyEditor);
        $id = $this->strategy($editor);

        Sanctum::actingAs($editor);
        $body = $this->postJson('/api/v1/strategies/' . $id . '/versions', [
            'config' => ['engine' => 'replay-v1', 'lookback_events' => 12],
            'code_ref' => 'abc123',
        ])->assertCreated()->json('data');

        $this->assertSame(2, $body['version']);
        $this->assertSame('research', $body['stage']);
        $this->assertSame('abc123', $body['code_ref']);

        $audit = DB::table('audit_events')->where('action', 'strategy.version_created')->get();
        $this->assertCount(1, $audit, 'a version without an audit row is a change nobody can explain');
        $this->assertSame($body['id'], $audit[0]->entity_id);
    }

    public function test_posting_the_same_config_twice_does_not_create_a_second_version(): void
    {
        $editor = $this->user(Role::StrategyEditor);
        $id = $this->strategy($editor);

        Sanctum::actingAs($editor);
        $first = $this->postJson('/api/v1/strategies/' . $id . '/versions', [
            'config' => ['engine' => 'replay-v1', 'lookback_events' => 12],
        ])->assertCreated()->json('data.id');

        // Same content, different key order: the hash must not care.
        $second = $this->postJson('/api/v1/strategies/' . $id . '/versions', [
            'config' => ['lookback_events' => 12, 'engine' => 'replay-v1'],
        ])->assertOk()->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(2, DB::table('strategy_versions')->where('strategy_id', $id)->count());
    }

    public function test_an_analyst_may_not_append_a_version(): void
    {
        $analyst = $this->user(Role::Analyst);
        $id = $this->strategy($analyst);

        Sanctum::actingAs($analyst);
        $this->postJson('/api/v1/strategies/' . $id . '/versions', ['config' => ['a' => 1]])->assertForbidden();
    }

    public function test_an_unknown_strategy_is_a_404_not_a_500(): void
    {
        Sanctum::actingAs($this->user(Role::StrategyEditor));

        $this->postJson('/api/v1/strategies/not-a-uuid/versions', ['config' => ['a' => 1]])->assertNotFound();
    }
}
