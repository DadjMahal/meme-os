<?php

declare(strict_types=1);

namespace App\Domain\AI\Adapters;

use App\Domain\AI\Contracts\AiProviderAdapter;
use App\Domain\AI\Dto\AiRequest;
use App\Domain\AI\Dto\AiResponse;

/**
 * A-010 — the `local-stub` provider (ADR-0021): deterministic, offline, and loud about being a stub.
 *
 * It exists so that the whole agent path — router, fact sheet, schema check, number grounding, insight row — can be
 * exercised without a key, without a network call and without pretending the output is intelligence. Two rules make
 * that honest:
 *
 *   - **deterministic**: the answer is a pure function of the request bytes. Same facts in, byte-identical text out,
 *     so a test can assert on it and a reviewer can re-run it.
 *   - **loudly a stub**: every title starts with `STUB —`, and `notes` in the UI says the same. A stub answer can
 *     never be mistaken for a model's.
 *
 * The content is built from the caller's fact sheet: it cites the first fact ids it was given and quotes their values
 * verbatim, which is exactly what the grounding check in `AgentRunner` requires. It invents no number.
 */
final class LocalStubAdapter implements AiProviderAdapter
{
    public const PROVIDER_KEY = 'local-stub';
    public const MODEL_ID = 'stub-1';

    /** ADR-0021: a stub makes no network call, so its latency is reported as measured, not guessed. */
    public function __construct(private readonly string $providerKey = self::PROVIDER_KEY)
    {
    }

    public function listModels(): array
    {
        return [self::MODEL_ID];
    }

    public function chat(AiRequest $request): AiResponse
    {
        $started = hrtime(true);

        $facts = $this->facts($request);
        $cited = array_slice(array_map('strval', array_keys($facts)), 0, 3);

        $title = 'STUB — local-stub does not interpret';
        $body = $cited === []
            ? 'The fact sheet is empty, so there is nothing to explain. This text comes from the local stub provider, not from a model.'
            : 'This text comes from the local stub provider, not from a model. Facts supplied: '
                . implode(', ', array_map(
                    static fn (string $id): string => $id . '=' . self::scalar($facts[$id]),
                    $cited,
                ))
                . '. No number above was computed here; each one is copied from the fact sheet.';

        $content = json_encode([
            'title' => $title,
            'body' => $body,
            'severity' => 'info',
            'cited_fact_ids' => $cited,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new AiResponse(
            providerKey: $this->providerKey,
            modelId: $request->modelId !== '' ? $request->modelId : self::MODEL_ID,
            content: $content,
            // Estimated from the bytes it was given and the bytes it returned: no tokenizer, so the number is an
            // approximation and is labelled as one by the caller (`ai_requests.tokens_*` is metadata only).
            tokensIn: (int) ceil(strlen(json_encode($request->messages, JSON_THROW_ON_ERROR)) / 4),
            tokensOut: (int) ceil(strlen($content) / 4),
            latencyMs: (int) (10 + (hrtime(true) - $started) / 1_000_000),
        );
    }

    /**
     * The fact sheet out of the last user message: the agent sends `{"facts": {...}}`.
     *
     * @return array<string,mixed>
     */
    private function facts(AiRequest $request): array
    {
        foreach (array_reverse($request->messages) as $message) {
            if (($message['role'] ?? '') !== 'user') {
                continue;
            }
            $decoded = json_decode((string) $message['content'], true);

            return is_array($decoded) && is_array($decoded['facts'] ?? null) ? $decoded['facts'] : [];
        }

        return [];
    }

    /** A fact rendered as the text the grounding check will look for: scalars verbatim, structures as JSON. */
    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES);
    }
}
