<?php

declare(strict_types=1);

namespace App\Domain\AI\Support;

use App\Domain\AI\Contracts\UsageRecorder;
use Illuminate\Support\Facades\DB;

/**
 * A-010 — writes `ai_requests` rows. Metadata only: the prompt and the completion are never stored here (spec 13.2),
 * which is why this recorder takes no text at all. The type system is the guard.
 */
final class DatabaseUsageRecorder implements UsageRecorder
{
    public function record(
        string $taskKey,
        string $providerKey,
        string $modelId,
        string $status,
        ?string $errorKind,
        bool $fallbackUsed,
        ?int $latencyMs,
        ?int $tokensIn,
        ?int $tokensOut,
    ): void {
        DB::table('ai_requests')->insert([
            'task_key' => $taskKey,
            'provider_key' => $providerKey,
            'model_id' => $modelId,
            'status' => $status,
            'error_kind' => $errorKind,
            'fallback_used' => $fallbackUsed,
            'latency_ms' => $latencyMs,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            // A stub provider does nothing that costs money; cost stays null rather than a made-up 0.
            'cost_usd' => null,
            'created_at' => now(),
        ]);
    }
}
