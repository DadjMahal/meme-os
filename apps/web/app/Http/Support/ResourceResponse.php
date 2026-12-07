<?php

declare(strict_types=1);

namespace App\Http\Support;

use App\Domain\Ui\ResourceRegistry;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;

/**
 * The ONE way a UI resource is returned (contracts/ui/v1/response.schema.json). `meta.source` and
 * `meta.kind` come from the registry, never from the controller: a controller cannot call its own
 * data "live" - only flipping the registry status (reviewed, shape-parity tested) can.
 */
final class ResourceResponse
{
    /** @param array<string,mixed> $data shape of the resource's widget, see contracts/ui/v1/WIDGETS.md */
    public static function make(ResourceRegistry $registry, string $key, array $data, ?DateTimeInterface $asOf, ?float $confidence = null, ?string $notes = null): JsonResponse
    {
        $res = $registry->resource($key) ?? abort(500, "UI resource {$key} is not in the registry");

        return response()->json([
            'data' => $data,
            'meta' => [
                'resource' => $key,
                'widget' => $res['widget'],
                'source' => $res['status'],
                'kind' => $res['kind'],
                'as_of' => $asOf?->format('Y-m-d\TH:i:s\Z'),
                'confidence' => $confidence,
                'notes' => $notes,
            ],
        ]);
    }
}
