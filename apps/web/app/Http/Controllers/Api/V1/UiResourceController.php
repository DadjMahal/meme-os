<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class UiResourceController
{
    /** GET /api/v1/ui/registry - navigation, widgets and build progress. Always real: it IS the registry. */
    public function registry(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        return response()->json(['data' => $registry->tree() + [
            'environment' => 'paper',
            'live_execution_enabled' => config('memeos.live_execution.enabled') === true,
        ]]);
    }

    /**
     * Serves the fixture of a resource whose registry status is `mock`. Routes are generated from the
     * registry in routes/api_v1.php, so this action disappears for a resource the moment it goes live.
     * as_of is null on purpose: dummy data has no observation time.
     */
    public function mock(Request $request, ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');
        $key = substr((string) $request->route()->getName(), strlen('mock.')); // route name is set by the generator in routes/api_v1.php

        return ResourceResponse::make($registry, $key, $registry->fixtureData($key), null, null, 'dummy data');
    }
}
