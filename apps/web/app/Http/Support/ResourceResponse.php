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
    public static function make(ResourceRegistry $registry, string $key, array $data, ?DateTimeInterface $asOf, ?float $confidence = null, ?string $notes = null, ?string $origin = null): JsonResponse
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
                'origin' => $origin ?? self::origin($data, (string) $res['status']),
            ],
        ]);
    }

    /**
     * ADR-0016: a payload is `synthetic` when its values are marked `synthetic:` (the generator's convention),
     * `mixed` when marked and unmarked values appear together, `real` when nothing is marked. Scanning the
     * values means no controller can quietly relabel generated numbers.
     */
    private static function origin(array $data, string $status): string
    {
        $marked = 0;
        $unmarked = 0;

        $walk = static function (mixed $value) use (&$walk, &$marked, &$unmarked): void {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $walk($item);
                }

                return;
            }
            if (! is_string($value)) {
                return;
            }
            if (str_starts_with($value, 'synthetic:')) {
                $marked++;

                return;
            }
            // Labels and prose are not data: only values that look like a number or a timestamp count as
            // "real" when deciding between `synthetic` and `mixed`.
            if (preg_match('/^-?[0-9]/', $value) === 1) {
                $unmarked++;
            }
        };
        $walk($data);

        return match (true) {
            $marked > 0 && $unmarked > 0 => 'mixed',
            $marked > 0 => 'synthetic',
            // A mock/demo resource is not observed market data, whatever its values happen to look like.
            $status === 'mock' => 'synthetic',
            default => 'real',
        };
    }
}
