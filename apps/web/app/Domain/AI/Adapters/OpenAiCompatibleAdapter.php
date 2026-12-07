<?php

declare(strict_types=1);


namespace App\Domain\AI\Adapters;

use App\Domain\AI\AiErrorKind;
use App\Domain\AI\AiProviderException;
use App\Domain\AI\Contracts\AiProviderAdapter;
use App\Domain\AI\Contracts\SecretResolver;
use App\Domain\AI\Dto\AiRequest;
use App\Domain\AI\Dto\AiResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Chat Completions over any OpenAI-compatible endpoint (OmniRoute, DeepSeek direct, vLLM, llama.cpp ...).
 * `baseUrl` already includes the version prefix, e.g. https://host/v1.
 *
 * Skeleton scope: non-streaming chat + model discovery + error mapping.
 * Follow-ups (BACKLOG A-0xx): SSE streaming with cancellation, tool calling, capability probe,
 * JSON-schema validation of the output, circuit breaker.
 */
final class OpenAiCompatibleAdapter implements AiProviderAdapter
{
    public function __construct(
        private readonly string $providerKey,
        private readonly string $baseUrl,
        private readonly ?string $secretRef,
        private readonly SecretResolver $secrets,
    ) {
    }

    public function listModels(): array
    {
        $json = $this->send('GET', '/models', null, 15_000);
        $ids = [];
        foreach (($json['data'] ?? []) as $model) {
            if (is_array($model) && isset($model['id'])) {
                $ids[] = (string) $model['id'];
            }
        }

        return $ids;
    }

    public function chat(AiRequest $request): AiResponse
    {
        $body = [
            'model' => $request->modelId,
            'messages' => $request->messages,
            'max_tokens' => $request->maxOutputTokens,
            'stream' => false,
        ];
        if ($request->jsonOutput) {
            $body['response_format'] = ['type' => 'json_object'];
        }

        $started = hrtime(true);
        $json = $this->send('POST', '/chat/completions', $body, $request->timeoutMs);
        $latencyMs = (int) ((hrtime(true) - $started) / 1_000_000);

        $content = $json['choices'][0]['message']['content'] ?? null;
        if (! is_string($content)) {
            throw new AiProviderException(AiErrorKind::SchemaInvalid, $this->providerKey, 'no message content');
        }

        return new AiResponse(
            providerKey: $this->providerKey,
            modelId: $request->modelId,
            content: $content,
            tokensIn: isset($json['usage']['prompt_tokens']) ? (int) $json['usage']['prompt_tokens'] : null,
            tokensOut: isset($json['usage']['completion_tokens']) ? (int) $json['usage']['completion_tokens'] : null,
            latencyMs: $latencyMs,
        );
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function send(string $method, string $path, ?array $body, int $timeoutMs): array
    {
        $http = Http::baseUrl(rtrim($this->baseUrl, '/'))->acceptJson()->timeout(max(1, (int) ceil($timeoutMs / 1000)));
        if ($this->secretRef !== null) {
            $http = $http->withToken($this->secrets->resolve($this->secretRef));
        }

        try {
            $response = $method === 'GET' ? $http->get($path) : $http->post($path, $body ?? []);
        } catch (ConnectionException) {
            throw new AiProviderException(AiErrorKind::Unavailable, $this->providerKey, 'connection failed or timed out');
        }

        if (! $response->successful()) {
            // Deliberately no response body here: it may echo prompt fragments.
            throw new AiProviderException(AiErrorKind::fromStatus($response->status()), $this->providerKey, 'http ' . $response->status());
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
