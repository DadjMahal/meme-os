<?php

declare(strict_types=1);


namespace App\Domain\AI\Dto;

final readonly class AiResponse
{
    public function __construct(
        public string $providerKey,
        public string $modelId,
        public string $content,
        public ?int $tokensIn,
        public ?int $tokensOut,
        public int $latencyMs,
        public bool $fallbackUsed = false,
    ) {
    }

    public function withFallbackUsed(): self
    {
        return new self($this->providerKey, $this->modelId, $this->content, $this->tokensIn, $this->tokensOut, $this->latencyMs, true);
    }
}
