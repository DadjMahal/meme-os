<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\AI\Contracts\AdapterFactory;
use App\Domain\Audit\AuditLogger;
use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Block A — the AI Control Center (A-003, A-004, A-005, A-006).
 *
 * The reader endpoints are deliberately blunt: `ai_requests` holds metadata only, so the usage screen can count and
 * average but can never show a prompt. Models and providers are listed with `secret_ref` reported as a **boolean**
 * ("has a key") instead of the reference itself — the reference is not a secret, but it is a map to one, and the
 * screen has no use for it.
 */
final class AiController
{
    /** A-003 — `ai.models` live: providers and their models, no secrets. */
    public function models(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = DB::table('ai_models as m')
            ->join('ai_providers as p', 'p.id', '=', 'm.provider_id')
            ->orderBy('p.key')
            ->orderBy('m.model_id')
            ->select([
                'p.key as provider_key', 'p.type as provider_type', 'p.enabled as provider_enabled',
                'p.secret_ref', 'p.health_state',
                'm.model_id', 'm.display_name', 'm.version_tag', 'm.verified_at', 'm.limits',
            ])
            ->get()
            ->map(static function ($row): array {
                $limits = json_decode((string) $row->limits, true);

                return [
                    'provider' => (string) $row->provider_key,
                    'model' => (string) $row->model_id,
                    'type' => (string) $row->provider_type,
                    'context' => is_array($limits) && isset($limits['max_output_tokens']) ? (string) $limits['max_output_tokens'] : null,
                    'health' => (string) $row->health_state,
                    'verified' => $row->verified_at === null ? 'no' : 'yes',
                    // Never the reference itself: the screen only needs to know whether one is configured.
                    'key' => $row->secret_ref === null ? 'none' : 'configured',
                ];
            })
            ->all();

        return ResourceResponse::make(
            $registry,
            'ai.models',
            [
                'columns' => [
                    ['key' => 'provider', 'label' => 'Provider', 'align' => 'left'],
                    ['key' => 'model', 'label' => 'Model', 'align' => 'left'],
                    ['key' => 'type', 'label' => 'Type', 'align' => 'left'],
                    ['key' => 'context', 'label' => 'Max output', 'align' => 'right'],
                    ['key' => 'health', 'label' => 'Health', 'align' => 'left'],
                    ['key' => 'verified', 'label' => 'Verified', 'align' => 'left'],
                    ['key' => 'key', 'label' => 'Key', 'align' => 'left'],
                ],
                'rows' => $rows,
            ],
            null,
            null,
            $rows === [] ? 'no providers are configured' : 'secret references are reported as "configured", never printed',
            'synthetic',
        );
    }

    /** A-004 — `ai.task_routes` live: which model answers which task, and the data class it may see. */
    public function taskRoutes(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = DB::table('ai_task_routes as r')
            ->leftJoin('ai_models as m', 'm.id', '=', 'r.model_id')
            ->leftJoin('ai_providers as p', 'p.id', '=', 'm.provider_id')
            ->leftJoin('ai_models as f', 'f.id', '=', 'r.fallback_model_id')
            ->orderBy('r.task_key')
            ->select([
                'r.task_key', 'r.classification', 'r.enabled', 'r.timeout_ms',
                'p.key as provider_key', 'm.model_id', 'f.model_id as fallback_model_id',
            ])
            ->get()
            ->map(static fn ($row): array => [
                'task' => (string) $row->task_key,
                'provider' => $row->provider_key === null ? null : (string) $row->provider_key,
                'model' => $row->model_id === null ? null : (string) $row->model_id,
                'fallback' => $row->fallback_model_id === null ? null : (string) $row->fallback_model_id,
                'class' => (string) $row->classification,
                'timeout' => $row->timeout_ms . ' ms',
                'enabled' => $row->enabled ? 'yes' : 'no',
            ])
            ->all();

        return ResourceResponse::make(
            $registry,
            'ai.task_routes',
            [
                'columns' => [
                    ['key' => 'task', 'label' => 'Task', 'align' => 'left'],
                    ['key' => 'provider', 'label' => 'Provider', 'align' => 'left'],
                    ['key' => 'model', 'label' => 'Primary', 'align' => 'left'],
                    ['key' => 'fallback', 'label' => 'Fallback', 'align' => 'left'],
                    ['key' => 'class', 'label' => 'Data class', 'align' => 'left'],
                    ['key' => 'timeout', 'label' => 'Timeout', 'align' => 'right'],
                    ['key' => 'enabled', 'label' => 'Enabled', 'align' => 'left'],
                ],
                'rows' => $rows,
            ],
            null,
            null,
            $rows === [] ? 'no task route is configured' : 'a route only runs when task, model and provider are all enabled',
            'synthetic',
        );
    }

    /** A-004 — `PUT /ai/task-routes/{task_key}`: change the route, audited. */
    public function updateRoute(Request $request, string $taskKey, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('ai.manage');

        $data = $request->validate([
            'model_id' => ['nullable', 'uuid', 'exists:ai_models,id'],
            'fallback_model_id' => ['nullable', 'uuid', 'exists:ai_models,id'],
            'enabled' => ['sometimes', 'boolean'],
            'timeout_ms' => ['sometimes', 'integer', 'min:100', 'max:600000'],
            'max_output_tokens' => ['sometimes', 'integer', 'min:16', 'max:200000'],
            'classification' => ['sometimes', 'string', 'in:public,internal,confidential'],
        ]);

        $before = DB::table('ai_task_routes')->where('task_key', $taskKey)->first();
        abort_if($before === null, 404, 'Unknown task key');

        DB::transaction(function () use ($taskKey, $data, $before, $audit): void {
            DB::table('ai_task_routes')->where('task_key', $taskKey)->update($data + ['updated_at' => now()]);

            $after = DB::table('ai_task_routes')->where('task_key', $taskKey)->first();
            $audit->record('ai.task_route_changed', 'ai_task_route', $taskKey, [
                'model_id' => $before->model_id,
                'enabled' => (bool) $before->enabled,
            ], [
                'model_id' => $after->model_id,
                'enabled' => (bool) $after->enabled,
            ]);
        });

        return response()->json(['data' => ['task_key' => $taskKey]]);
    }

    /**
     * A-005 — `POST /ai/providers/{provider}/test`.
     *
     * The probe is a real `chat` call through the adapter with a one-fact sheet, so what it proves is what the router
     * will get. For `local-stub` it proves determinism instead of connectivity: no socket is opened at all. The result
     * updates `health_state`/`health_checked_at` and is audited.
     */
    public function testProvider(
        string $provider,
        AdapterFactory $adapters,
        AuditLogger $audit,
    ): JsonResponse {
        Gate::authorize('ai.manage');

        $row = DB::table('ai_providers')->where('key', $provider)->first();
        abort_if($row === null, 404, 'Unknown provider');

        $started = hrtime(true);
        try {
            $response = $adapters->forProvider($provider)->chat(new \App\Domain\AI\Dto\AiRequest(
                modelId: (string) (DB::table('ai_models')->where('provider_id', $row->id)->value('model_id') ?? ''),
                messages: [
                    ['role' => 'system', 'content' => 'probe'],
                    ['role' => 'user', 'content' => (string) json_encode(['facts' => ['probe.sent' => 1]])],
                ],
                timeoutMs: 5000,
                maxOutputTokens: 64,
            ));
            $ok = true;
            $detail = mb_substr($response->content, 0, 160);
        } catch (\Throwable $e) {
            $ok = false;
            $detail = $e::class . ': ' . $e->getMessage();
        }

        $latencyMs = (int) ((hrtime(true) - $started) / 1_000_000);

        DB::table('ai_providers')->where('key', $provider)->update([
            'health_state' => $ok ? 'ok' : 'down',
            'health_checked_at' => now(),
            'updated_at' => now(),
        ]);

        $audit->record('ai.provider_tested', 'ai_provider', (string) $row->id, null, [
            'provider' => $provider,
            'result' => $ok ? 'ok' : 'down',
            'latency_ms' => $latencyMs,
        ]);

        return response()->json([
            'data' => [
                'provider' => $provider,
                'ok' => $ok,
                'latency_ms' => $latencyMs,
                'detail' => $detail,
            ],
        ]);
    }

    /**
     * A-006 — `ai.usage` live: aggregates from `ai_requests`.
     *
     * With no requests the counters are genuine zeros and the cost is **null**: nothing was spent, and "0 USD" would
     * be a claim about pricing that this endpoint cannot make (the stub is free and no paid provider is configured).
     */
    public function usage(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $today = DB::table('ai_requests')->where('created_at', '>=', now()->startOfDay());
        $ok = (clone $today)->where('status', 'ok')->count();
        $errors = (clone $today)->where('status', '!=', 'ok')->count();
        $avgLatency = (clone $today)->whereNotNull('latency_ms')->avg('latency_ms');
        $tokens = (int) (clone $today)->sum('tokens_in') + (int) (clone $today)->sum('tokens_out');
        // sum() over an empty set is 0, which would turn "nobody priced anything" into a measured zero. A price is
        // only known when at least one priced request exists; otherwise the tile stays null (unknown).
        $cost = (clone $today)->whereNotNull('cost_usd')->count() === 0
            ? null
            : (float) (clone $today)->whereNotNull('cost_usd')->sum('cost_usd');
        $lastAt = (clone $today)->max('created_at');

        $tiles = [
            ['label' => 'Requests today', 'value' => (string) $ok, 'unit' => null, 'state' => 'ok', 'hint' => 'status ok'],
            ['label' => 'Errors today', 'value' => (string) $errors, 'unit' => null, 'state' => $errors === 0 ? 'ok' : 'warn', 'hint' => 'every non-ok status'],
            ['label' => 'Avg latency', 'value' => $avgLatency === null ? null : (string) round((float) $avgLatency), 'unit' => 'ms', 'state' => 'ok', 'hint' => 'metadata only'],
            ['label' => 'Tokens today', 'value' => (string) $tokens, 'unit' => null, 'state' => 'ok', 'hint' => 'in + out, approximated by the stub'],
            ['label' => 'Cost today', 'value' => $cost === null ? null : (string) round((float) $cost, 6), 'unit' => 'USD', 'state' => 'unknown', 'hint' => 'no priced provider is configured'],
            ['label' => 'Last request', 'value' => $lastAt === null ? null : substr((string) $lastAt, 11, 8), 'unit' => null, 'state' => $lastAt === null ? 'unknown' : 'ok', 'hint' => 'UTC'],
        ];

        return ResourceResponse::make(
            $registry,
            'ai.usage',
            ['tiles' => $tiles],
            $lastAt === null ? null : new \Illuminate\Support\Carbon((string) $lastAt),
            null,
            'aggregated from ai_requests; prompts and completions are never stored',
            'synthetic',
        );
    }
}
