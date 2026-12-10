<?php

declare(strict_types=1);


namespace App\Http\Controllers\Api\V1;

use App\Domain\Simulations\Actions\StartSimulation;
use App\Domain\Simulations\Models\SimulationRun;
use App\Domain\Simulations\SimulationMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class SimulationController
{
    /** POST /api/v1/simulations (spec 17.2) */
    public function store(Request $request, StartSimulation $action): JsonResponse
    {
        Gate::authorize('simulations.create');

        $data = $request->validate([
            'mode' => ['required', Rule::enum(SimulationMode::class)],
            'dataset_ref' => ['required', 'string', 'max:512'],
            'dataset_hash' => ['nullable', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
            'strategy_version_id' => ['nullable', 'uuid', 'exists:strategy_versions,id'],
            'config' => ['required', 'array'],
            'config.strategy' => ['required', 'array'],
            'config.latency' => ['required', 'array'],
            'config.fill' => ['required', 'array'],
            // Amounts are decimal strings in base units - JSON numbers are rejected on purpose (ADR-0005).
            'config.start_cash_quote' => ['required', 'string', 'regex:/^[0-9]+$/'],
            'budget_grid' => ['sometimes', 'array', 'max:32'],
            'budget_grid.*' => ['string', 'regex:/^[0-9]+$/'],
        ]);

        $run = $action->handle((int) $request->user()->getAuthIdentifier(), $data);

        return response()->json(['data' => $this->present($run)], 202);
    }

    /** GET /api/v1/simulations/{simulation} (spec 17.2) */
    public function show(SimulationRun $simulation): JsonResponse
    {
        Gate::authorize('simulations.view');

        return response()->json(['data' => $this->present($simulation)]);
    }

    /** @return array<string,mixed> */
    private function present(SimulationRun $run): array
    {
        return [
            'id' => $run->id,
            'mode' => $run->mode->value,
            'environment' => 'paper',           // UI badge source (spec 18.3)
            'status' => $run->status,
            'dataset_ref' => $run->dataset_ref,
            'engine_version' => $run->engine_version,
            'fill_model_version' => $run->fill_model_version,
            'config_fingerprint' => $run->config_fingerprint,
            'result_hash' => $run->result_hash,
            'summary' => $run->summary,         // null until the engine reports; never fabricated here
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }
}
