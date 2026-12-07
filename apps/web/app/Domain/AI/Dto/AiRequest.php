<?php

declare(strict_types=1);


namespace App\Domain\AI\Dto;

final readonly class AiRequest
{
    /** @param list<array{role:string,content:string}> $messages */
    public function __construct(
        public string $modelId,
        public array $messages,
        public int $timeoutMs,
        public int $maxOutputTokens,
        public bool $jsonOutput = false,
    ) {
    }
}
