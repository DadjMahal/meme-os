<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A-010 (ADR-0021) — the one seeded provider is `local-stub`, and it holds **no key at all**.
 *
 * The rule this seeder enforces is the one that matters for a demo: nothing in this repository can reach a paid
 * model. `secret_ref` is null, the base URL is null, the type is `local`. Every agent task key in the catalog points
 * at it, so the agent loop runs end to end and every answer is visibly a stub.
 */
final class AiCatalogSeeder extends Seeder
{
    /**
     * Exactly the `ai_task_key` values of the `ai_agent` jobs in contracts/analytics/v1/jobs.json.
     * A key that is not in that list would be a route nothing can ever call, and a missing one would make an
     * enabled agent job fail with `NotConfigured` — so the two lists must stay identical.
     */
    private const TASK_KEYS = [
        'market.overview',
        'wallet.research',
        'token.dossier',
        'fraud.explain',
        'strategy.research',
        'performance.report',
    ];

    public function run(): void
    {
        $providerId = DB::table('ai_providers')->where('key', 'local-stub')->value('id') ?? (string) Str::uuid();

        if (! DB::table('ai_providers')->where('key', 'local-stub')->exists()) {
            DB::table('ai_providers')->insert([
                'id' => $providerId,
                'key' => 'local-stub',
                'type' => 'local',
                'base_url' => null,
                'secret_ref' => null,
                'auth_mode' => 'none',
                'options' => json_encode(['deterministic' => true]),
                'max_classification' => 'confidential',
                'enabled' => true,
                'health_state' => 'unknown',
                'health_checked_at' => null,
            ]);
        }

        $modelId = DB::table('ai_models')
            ->where('provider_id', $providerId)
            ->where('model_id', 'stub-1')
            ->value('id') ?? (string) Str::uuid();

        if (! DB::table('ai_models')->where('id', $modelId)->exists()) {
            DB::table('ai_models')->insert([
                'id' => $modelId,
                'provider_id' => $providerId,
                'model_id' => 'stub-1',
                'display_name' => 'Local stub (not a model)',
                'version_tag' => 'stub-1',
                'capabilities' => json_encode(['json_schema' => true, 'streaming' => false, 'tools' => false]),
                'limits' => json_encode(['timeout_ms' => 5000, 'max_output_tokens' => 800]),
                'verified_at' => now(),
            ]);
        }

        // Stale routes from an earlier key list would stay behind forever and point at task keys no job has, so
        // the seeder removes the routes it used to own. It only touches rows on the stub model — a route to a real
        // provider is never deleted here.
        DB::table('ai_task_routes')
            ->where('model_id', $modelId)
            ->whereNotIn('task_key', self::TASK_KEYS)
            ->delete();

        foreach (self::TASK_KEYS as $taskKey) {
            DB::table('ai_task_routes')->updateOrInsert(
                ['task_key' => $taskKey],
                [
                    'model_id' => $modelId,
                    'fallback_model_id' => null,
                    'timeout_ms' => 5000,
                    'max_output_tokens' => 800,
                    'output_schema' => json_encode(['title', 'body', 'severity', 'cited_fact_ids']),
                    'policy' => json_encode(['on_unavailable' => 'skip']),
                    'classification' => 'internal',
                    'enabled' => true,
                ],
            );
        }
    }
}
