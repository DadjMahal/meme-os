<?php

declare(strict_types=1);


namespace App\Domain\AI\Contracts;

/** Writes ai_requests rows: metadata only, never prompt or completion text (spec 13.2). */
interface UsageRecorder
{
    public function record(string $taskKey, string $providerKey, string $modelId, string $status, ?string $errorKind, bool $fallbackUsed, ?int $latencyMs, ?int $tokensIn, ?int $tokensOut): void;
}
