<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Tests\TestCase;

/**
 * Task W-032 (ADR-0016): every UI response says where its numbers come from.
 * Generated (synthetic) values are marked by the generator with a `synthetic:` prefix, so the origin is a
 * property of the payload — a controller cannot relabel it.
 */
final class ResourceOriginTest extends TestCase
{
    private function origin(array $data): string
    {
        $response = ResourceResponse::make(app(ResourceRegistry::class), 'system.pulse', $data, null);
        $json = json_decode((string) $response->getContent(), true);

        return (string) $json['meta']['origin'];
    }

    public function test_marked_values_are_synthetic(): void
    {
        $this->assertSame('synthetic', $this->origin([
            'tiles' => [
                ['label' => 'Events / min', 'value' => 'synthetic:1180', 'unit' => null, 'state' => 'ok', 'hint' => 'synthetic:generated'],
            ],
        ]));
    }

    public function test_unmarked_values_are_real(): void
    {
        $this->assertSame('real', $this->origin([
            'tiles' => [
                ['label' => 'Events / min', 'value' => '1180', 'unit' => null, 'state' => 'ok', 'hint' => null],
            ],
        ]));
    }

    public function test_both_together_are_mixed(): void
    {
        $this->assertSame('mixed', $this->origin([
            'tiles' => [
                ['label' => 'Events / min', 'value' => 'synthetic:1180', 'unit' => null, 'state' => 'ok', 'hint' => null],
                ['label' => 'Queue depth', 'value' => '0', 'unit' => null, 'state' => 'ok', 'hint' => null],
            ],
        ]));
    }

    public function test_every_mock_resource_reports_an_origin(): void
    {
        $registry = app(ResourceRegistry::class);

        foreach (array_keys($registry->doc()['resources']) as $key) {
            $json = json_decode(
                (string) ResourceResponse::make($registry, $key, ['probe' => 'ok'], null)->getContent(),
                true,
            );
            $this->assertContains(
                $json['meta']['origin'],
                ['real', 'synthetic', 'mixed'],
                "resource {$key} must declare meta.origin",
            );
        }
    }
}
