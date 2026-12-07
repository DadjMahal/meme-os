<?php

declare(strict_types=1);

namespace App\Domain\Ui;

use RuntimeException;

/**
 * Read-only view of contracts/ui/v1/resources.json (ADR-0009): which widget shows which resource
 * and whether that resource is still dummy data. The UI, the mock routes and the Build Progress
 * page all read THIS - there is no second list of "what is done".
 */
final class ResourceRegistry
{
    /** @var array<string,mixed>|null */
    private ?array $doc = null;

    public function __construct(private readonly string $contractsPath)
    {
    }

    /** @return array<string,mixed> */
    public function doc(): array
    {
        if ($this->doc === null) {
            $file = $this->contractsPath . '/ui/v1/resources.json';
            $raw = @file_get_contents($file);
            if ($raw === false) {
                throw new RuntimeException("UI registry not readable: {$file} (check MEMEOS_CONTRACTS_PATH)");
            }
            $this->doc = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        }

        return $this->doc;
    }

    /** @return array<string,mixed>|null */
    public function resource(string $key): ?array
    {
        return $this->doc()['resources'][$key] ?? null;
    }

    /** @return array<string,array<string,mixed>> resources still served from fixtures */
    public function mockResources(): array
    {
        return array_filter($this->doc()['resources'], static fn (array $r): bool => $r['status'] === 'mock');
    }

    public function hasSection(string $key): bool
    {
        return in_array($key, array_column($this->doc()['sections'], 'key'), true);
    }

    /** @return array<string,mixed> the `data` part of the resource's fixture */
    public function fixtureData(string $key): array
    {
        $res = $this->resource($key) ?? throw new RuntimeException("Unknown UI resource {$key}");
        $file = $this->contractsPath . '/ui/v1/fixtures/' . basename($res['fixture']);
        $doc = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);

        return $doc['data'];
    }

    /**
     * Sections with their widgets resolved against the resource table + mock/partial/live counters.
     *
     * @return array{sections:list<array<string,mixed>>,totals:array<string,int>,phases:array<string,string>}
     */
    public function tree(): array
    {
        $doc = $this->doc();
        $totals = ['total' => 0, 'mock' => 0, 'partial' => 0, 'live' => 0];
        $sections = [];
        foreach ($doc['sections'] as $section) {
            $count = ['total' => 0, 'mock' => 0, 'partial' => 0, 'live' => 0];
            $widgets = [];
            foreach ($section['widgets'] as $widget) {
                $res = $doc['resources'][$widget['resource']];
                $widgets[] = $widget + ['path' => $res['path'], 'widget' => $res['widget'], 'kind' => $res['kind'], 'status' => $res['status'], 'phase' => $res['phase'], 'task' => $res['task']];
                $count['total']++;
                $count[$res['status']]++;
            }
            foreach ($count as $k => $v) {
                $totals[$k] += $v;
            }
            $sections[] = ['key' => $section['key'], 'title' => $section['title'], 'widgets' => $widgets, 'progress' => $count];
        }

        return ['sections' => $sections, 'totals' => $totals, 'phases' => $doc['phases']];
    }
}
