<?php

namespace Tests\Feature\Ui;

use App\Domain\Identity\Role;
use App\Domain\Ui\ResourceRegistry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Task F-006: shape parity for EVERY UI resource, driven by contracts/ui/v1/resources.json.
 *
 * For each of the 37 resources:
 *   - GET its path (a demo id fills {id}) -> 200
 *   - the wrapper matches contracts/ui/v1/response.schema.json
 *   - meta.source / meta.kind / meta.widget / meta.resource equal the registry
 *   - status mock      -> data is byte-identical to the fixture
 *   - status partial/live -> the key structure of data equals the fixture's (empty row lists allowed,
 *     a different column set is not) per contracts/ui/v1/WIDGETS.md
 *
 * The second test proves the mechanism: flipping one mock resource to `live` WITHOUT a real route makes
 * the contract fail (404), which is exactly what the acceptance criteria ask to verify and roll back.
 */
final class ResourceContractTest extends TestCase
{
    use RefreshDatabase;

    /** @return iterable<string,array{string}> */
    public static function resourceKeys(): iterable
    {
        $file = dirname(__DIR__, 5) . '/contracts/ui/v1/resources.json';
        $doc = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        foreach (array_keys($doc['resources']) as $key) {
            yield $key => [$key];
        }
    }

    private function registry(): ResourceRegistry
    {
        return app(ResourceRegistry::class);
    }

    private function operator(): User
    {
        return User::factory()->create(['role' => Role::Operator->value]);
    }

    /** @return array<string,mixed> */
    private function fixtureData(string $key): array
    {
        return $this->registry()->fixtureData($key);
    }

    /**
     * Structural parity per WIDGETS.md rule 3: the same key sets (columns included), but a live scalar may
     * be `null` ("unknown" is legal, a missing column is not) and an empty row list is allowed.
     */
    private function sameShape(mixed $fixture, mixed $live): bool
    {
        if (is_array($fixture) !== is_array($live)) {
            return false;
        }

        if (! is_array($fixture)) {
            return true; // scalars and nulls are interchangeable here
        }

        if ($fixture === [] || $live === []) {
            return true; // an empty list (no rows yet) is allowed
        }

        if (array_is_list($fixture) || array_is_list($live)) {
            if (! array_is_list($fixture) || ! array_is_list($live)) {
                return false;
            }

            return $this->sameShape($fixture[0], $live[0]);
        }

        $fixtureKeys = array_keys($fixture);
        $liveKeys = array_keys($live);
        sort($fixtureKeys);
        sort($liveKeys);
        if ($fixtureKeys !== $liveKeys) {
            return false;
        }

        foreach ($fixtureKeys as $key) {
            if (! $this->sameShape($fixture[$key], $live[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The wrapper contract of contracts/ui/v1/response.schema.json, checked without a schema library.
     *
     * @param array<string,mixed> $body
     */
    private function assertWrapperMatchesSchema(array $body, string $key): void
    {
        $this->assertSame(['data', 'meta'], array_keys($body), "{$key}: wrapper must be exactly {data, meta}");
        $this->assertIsArray($body['data'], "{$key}: data must be an object");

        $meta = $body['meta'];
        $this->assertSame(
            // W-032/ADR-0016: meta.origin tells the reader whether the numbers are real, generated or both.
            ['resource', 'widget', 'source', 'kind', 'as_of', 'stale', 'confidence', 'notes', 'origin'],
            array_keys($meta),
            "{$key}: meta keys must match the schema (additionalProperties: false)"
        );
        $this->assertContains($meta['origin'], ['real', 'synthetic', 'mixed'], "{$key}: origin must be real, synthetic or mixed");
        $this->assertContains($meta['widget'], ['stat_tiles', 'table', 'line', 'bars', 'list', 'kv']);
        $this->assertContains($meta['source'], ['mock', 'partial', 'live']);
        $this->assertContains($meta['kind'], ['onchain_fact', 'provider_estimate', 'derived_metric', 'ai_interpretation', 'paper_simulation', 'system']);
        $this->assertTrue($meta['as_of'] === null || is_string($meta['as_of']), "{$key}: as_of must be a string or null");
        $this->assertTrue($meta['confidence'] === null || (is_numeric($meta['confidence']) && $meta['confidence'] >= 0 && $meta['confidence'] <= 1));
        $this->assertTrue($meta['notes'] === null || is_string($meta['notes']));

        // W-210: freshness is part of the contract, and mock data can never be fresh.
        $this->assertIsBool($meta['stale'], "{$key}: stale must be boolean");
        if ($meta['source'] === 'mock') {
            $this->assertTrue($meta['stale'], "{$key}: mock data cannot be fresh");
        }

        // Widget shape from WIDGETS.md.
        $data = $body['data'];
        switch ($meta['widget']) {
            case 'stat_tiles':
                $this->assertArrayHasKey('tiles', $data, "{$key}: stat_tiles needs data.tiles");
                break;
            case 'table':
                $this->assertArrayHasKey('columns', $data, "{$key}: table needs data.columns");
                $this->assertArrayHasKey('rows', $data, "{$key}: table needs data.rows");
                $this->assertIsArray($data['columns']);
                $this->assertIsArray($data['rows']);
                break;
            case 'line':
                $this->assertArrayHasKey('series', $data, "{$key}: line needs data.series");
                break;
            case 'bars':
                $this->assertArrayHasKey('bars', $data, "{$key}: bars needs data.bars");
                break;
            case 'list':
                $this->assertArrayHasKey('items', $data, "{$key}: list needs data.items");
                break;
            case 'kv':
                $this->assertArrayHasKey('pairs', $data, "{$key}: kv needs data.pairs");
                break;
        }
    }

    #[DataProvider('resourceKeys')]
    public function test_every_registered_resource_satisfies_its_contract(string $key): void
    {
        Sanctum::actingAs($this->operator());

        $res = $this->registry()->resource($key);
        $this->assertNotNull($res, "{$key} is not in the registry");

        $path = (string) preg_replace('/\{\w+\}/', 'demo-id', (string) $res['path']);
        $response = $this->getJson('/api/v1' . $path);
        $response->assertOk();

        $body = $response->json();
        $this->assertWrapperMatchesSchema($body, $key);

        // meta is taken from the registry by ResourceResponse, never by the controller.
        $this->assertSame($key, $body['meta']['resource']);
        $this->assertSame($res['status'], $body['meta']['source']);
        $this->assertSame($res['kind'], $body['meta']['kind']);
        $this->assertSame($res['widget'], $body['meta']['widget']);

        $fixture = $this->fixtureData($key);
        if ($res['status'] === 'mock') {
            // assertEquals, not assertSame: 13.0 and 13 are the same chart coordinate (PHP re-encodes
            // a float with a zero fraction as an int, the contract only cares about values).
            $this->assertEquals($fixture, $body['data'], "{$key}: a mock resource must serve its fixture unchanged");
            $this->assertNull($body['meta']['as_of'], "{$key}: dummy data has no observation time");
        } else {
            $this->assertTrue(
                $this->sameShape($fixture, $body['data']),
                "{$key}: a {$res['status']} endpoint must keep the fixture's key structure (WIDGETS.md rule 3)"
            );
        }
    }

    public function test_flipping_a_mock_resource_to_live_without_a_route_breaks_the_contract(): void
    {
        $key = 'market.tape';
        $this->assertSame('mock', $this->registry()->resource($key)['status']);

        // Copy the contracts tree and publish a registry where market.pulse claims to be live.
        $tmp = storage_path('app/test-contracts-' . uniqid());
        File::copyDirectory(base_path('../../contracts'), $tmp);
        $doc = json_decode((string) file_get_contents($tmp . '/ui/v1/resources.json'), true, 32, JSON_THROW_ON_ERROR);
        $doc['resources'][$key]['status'] = 'live';
        file_put_contents($tmp . '/ui/v1/resources.json', json_encode($doc, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        try {
            $flipped = new ResourceRegistry($tmp);
            $path = (string) $flipped->resource($key)['path'];

            // 1. The mock-route generator (routes/api_v1.php) no longer lists the resource: its route
            //    disappears on the next boot. This is the same code path the application itself uses.
            $this->assertArrayNotHasKey($key, $flipped->mockResources(), 'a live resource must not get a mock route');

            // 2. No non-generated route serves that path, so the widget would get a 404 while the
            //    registry claims the data is real. That is exactly why the flip must be one commit with
            //    a real endpoint and this test (AGENTS.md S-5).
            $real = collect(app('router')->getRoutes()->getRoutes())
                ->reject(fn ($route): bool => str_starts_with((string) $route->getName(), 'mock.'))
                ->filter(fn ($route): bool => $route->uri() === ltrim($path, '/'));
            $this->assertCount(0, $real, "{$key} has no real endpoint, so flipping it to live would break the widget");
        } finally {
            File::deleteDirectory($tmp);
        }
    }
}
