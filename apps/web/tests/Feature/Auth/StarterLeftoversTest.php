<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

/*
 | Sprint 04 — F-201: no starter-kit leftovers in what the browser renders. The bare word "Laravel"
 | is allowed only in the single code comment in memeos/data/api.ts that explains the request path;
 | every other occurrence, and every starter-kit link or title, is a defect.
 */
class StarterLeftoversTest extends TestCase
{
    private const FORBIDDEN = [
        'Laravel Starter Kit',
        'laravel/vue-starter-kit',
        'laravel.com/docs/starter-kits',
        'Starter Kit',
    ];

    /** @return array<string,array<int,string>> */
    private function files(): array
    {
        $root = base_path('resources');
        $out = ['all' => [], 'api' => []];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if (! $file->isFile()) {
                continue;
            }
            if (! preg_match('/\.(vue|ts|blade\.php)$/', $file->getFilename())) {
                continue;
            }
            $lines = file($file->getPathname()) ?: [];
            foreach ($lines as $n => $line) {
                $out['all'][] = $file->getPathname().':'.($n + 1).':'.$line;
                if (str_ends_with($file->getPathname(), 'memeos/data/api.ts')) {
                    $out['api'][] = $file->getPathname().':'.($n + 1).':'.$line;
                }
            }
        }

        return $out;
    }

    public function test_no_starter_kit_titles_or_links_remain(): void
    {
        $files = $this->files();

        foreach (self::FORBIDDEN as $needle) {
            $hits = array_values(array_filter($files['all'], static fn (string $l): bool => str_contains($l, $needle)));
            $this->assertSame([], $hits, "starter kit leftover: {$needle}");
        }
    }

    public function test_the_bare_framework_name_only_appears_in_the_documented_exception(): void
    {
        $files = $this->files();

        $withWord = array_values(array_filter($files['all'], static fn (string $l): bool => str_contains($l, 'Laravel')));
        $allowed = $files['api'];

        foreach ($withWord as $hit) {
            $this->assertContains($hit, $allowed, 'unexpected framework name in a visible line: '.$hit);
        }
    }
}
