<?php

declare(strict_types=1);

namespace App\Domain\AI\Support;

use App\Domain\AI\Contracts\RouteRepository;
use App\Domain\AI\DataClassification;
use App\Domain\AI\Dto\ResolvedRoute;
use App\Domain\AI\Dto\RouteCandidate;
use Illuminate\Support\Facades\DB;

/**
 * A-010 — the route table, read the way `TaskRouter` needs it: task key plus its model row plus its provider row.
 *
 * A route is only usable when the task, the model and the provider are all enabled. A disabled provider must not be
 * handed a call just because a route still points at it; that is the difference between "paused" and "broken".
 */
final class DatabaseRouteRepository implements RouteRepository
{
    public function find(string $taskKey): ?ResolvedRoute
    {
        $route = DB::table('ai_task_routes as r')
            ->join('ai_models as m', 'm.id', '=', 'r.model_id')
            ->join('ai_providers as p', 'p.id', '=', 'm.provider_id')
            ->where('r.task_key', $taskKey)
            ->where('r.enabled', true)
            ->where('p.enabled', true)
            ->select([
                'r.task_key', 'r.timeout_ms', 'r.max_output_tokens', 'r.output_schema',
                'm.model_id', 'p.key as provider_key', 'p.max_classification',
            ])
            ->first();

        if ($route === null) {
            return null;
        }

        $candidates = [new RouteCandidate(
            providerKey: (string) $route->provider_key,
            modelId: (string) $route->model_id,
            providerMaxClassification: DataClassification::from((string) $route->max_classification),
        )];

        $fallback = DB::table('ai_task_routes as r')
            ->join('ai_models as m', 'm.id', '=', 'r.fallback_model_id')
            ->join('ai_providers as p', 'p.id', '=', 'm.provider_id')
            ->where('r.task_key', $taskKey)
            ->where('r.enabled', true)
            ->where('p.enabled', true)
            ->select(['m.model_id', 'p.key as provider_key', 'p.max_classification'])
            ->first();

        if ($fallback !== null) {
            $candidates[] = new RouteCandidate(
                providerKey: (string) $fallback->provider_key,
                modelId: (string) $fallback->model_id,
                providerMaxClassification: DataClassification::from((string) $fallback->max_classification),
            );
        }

        return new ResolvedRoute(
            taskKey: $taskKey,
            candidates: $candidates,
            timeoutMs: (int) $route->timeout_ms,
            maxOutputTokens: (int) $route->max_output_tokens,
            jsonOutput: $route->output_schema !== null,
        );
    }
}
