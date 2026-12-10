<?php

declare(strict_types=1);

namespace App\Domain\AI\Support;

use App\Domain\AI\Adapters\LocalStubAdapter;
use App\Domain\AI\Adapters\OpenAiCompatibleAdapter;
use App\Domain\AI\AiErrorKind;
use App\Domain\AI\AiProviderException;
use App\Domain\AI\Contracts\AdapterFactory;
use App\Domain\AI\Contracts\AiProviderAdapter;
use App\Domain\AI\Contracts\SecretResolver;
use Illuminate\Support\Facades\DB;

/**
 * A-010 — builds an adapter from the `ai_providers` row.
 *
 * Before this existed there was no binding for `AdapterFactory` at all, so `TaskRouter` could not run a single call:
 * the agent path was wired on paper only. The factory maps the provider TYPE (never the key) to an adapter class, so
 * adding a provider of a known type needs no code.
 *
 * `local` is answered by `LocalStubAdapter`; `openai_compatible` and `omniroute` share one adapter because they speak
 * the same protocol. An unknown type is a `NotConfigured` exception rather than a silent fallback to a stub — a
 * misconfigured provider must not quietly answer with stub text.
 */
final class DatabaseAdapterFactory implements AdapterFactory
{
    /** @var array<string,AiProviderAdapter> */
    private array $built = [];

    public function __construct(private readonly SecretResolver $secrets)
    {
    }

    public function forProvider(string $providerKey): AiProviderAdapter
    {
        if (isset($this->built[$providerKey])) {
            return $this->built[$providerKey];
        }

        $provider = DB::table('ai_providers')->where('key', $providerKey)->first();
        if ($provider === null) {
            throw new AiProviderException(AiErrorKind::NotConfigured, $providerKey, 'provider is not in ai_providers');
        }

        $adapter = match ((string) $provider->type) {
            'local' => new LocalStubAdapter($providerKey),
            'openai_compatible', 'omniroute', 'direct' => new OpenAiCompatibleAdapter(
                providerKey: $providerKey,
                baseUrl: (string) $provider->base_url,
                secretRef: $provider->secret_ref === null ? null : (string) $provider->secret_ref,
                secrets: $this->secrets,
            ),
            default => throw new AiProviderException(AiErrorKind::NotConfigured, $providerKey, 'unsupported provider type ' . $provider->type),
        };

        return $this->built[$providerKey] = $adapter;
    }
}
