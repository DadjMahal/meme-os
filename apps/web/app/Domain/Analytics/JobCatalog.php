<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use RuntimeException;

/** Read-only view of contracts/analytics/v1/jobs.json with defaults applied. Job definitions live in git, state lives in the DB. */
final class JobCatalog
{
    /** @var array<string,array<string,mixed>>|null */
    private ?array $jobs = null;

    public function __construct(private readonly string $contractsPath)
    {
    }

    /** @return array<string,array<string,mixed>> keyed by job key, in catalog order */
    public function all(): array
    {
        if ($this->jobs === null) {
            $file = $this->contractsPath . '/analytics/v1/jobs.json';
            $raw = @file_get_contents($file);
            if ($raw === false) {
                throw new RuntimeException("Analytics catalog not readable: {$file} (check MEMEOS_CONTRACTS_PATH)");
            }
            $doc = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            $defaults = array_filter($doc['defaults'], static fn ($v): bool => $v !== null);
            $this->jobs = [];
            foreach ($doc['jobs'] as $job) {
                $this->jobs[$job['key']] = $job + $defaults;
            }
        }

        return $this->jobs;
    }

    /** @return array<string,mixed>|null */
    public function find(string $key): ?array
    {
        return $this->all()[$key] ?? null;
    }
}
