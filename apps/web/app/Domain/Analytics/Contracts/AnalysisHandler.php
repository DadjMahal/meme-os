<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Contracts;

/** A deterministic analysis that runs inside Laravel. Must be idempotent for a given window. */
interface AnalysisHandler
{
    /**
     * @param array<string,mixed> $job catalog entry
     * @return array<string,mixed> metrics stored on the run (integers / decimal strings; unknown = null)
     */
    public function run(array $job, int $windowStartS, int $windowEndS): array;
}
