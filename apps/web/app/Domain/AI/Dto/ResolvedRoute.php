<?php

declare(strict_types=1);


namespace App\Domain\AI\Dto;

final readonly class ResolvedRoute
{
    /** @param list<RouteCandidate> $candidates primary first, then fallback(s) */
    public function __construct(
        public string $taskKey,
        public array $candidates,
        public int $timeoutMs,
        public int $maxOutputTokens,
        public bool $jsonOutput,
    ) {
    }
}
