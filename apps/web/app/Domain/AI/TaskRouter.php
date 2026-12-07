<?php

declare(strict_types=1);


namespace App\Domain\AI;

use App\Domain\AI\Contracts\AdapterFactory;
use App\Domain\AI\Contracts\RouteRepository;
use App\Domain\AI\Contracts\UsageRecorder;
use App\Domain\AI\Dto\AiRequest;
use App\Domain\AI\Dto\AiResponse;

/**
 * The single entry point for every AI call in MEME OS: business code asks for a TASK KEY
 * ("wallet.research"), never for a provider or a model (spec 11.2).
 *
 * Guarantees:
 *   - data-classification policy is enforced BEFORE any byte leaves the server;
 *   - primary -> fallback on auth / 404 / 429 / 5xx / timeout (spec 18.2);
 *   - every attempt is recorded (metadata only);
 *   - a failure here is an AiProviderException and nothing else: callers on the data /
 *     scoring / simulation side must keep working when AI is down (spec 18.1).
 */
final class TaskRouter
{
    public function __construct(
        private readonly RouteRepository $routes,
        private readonly AdapterFactory $adapters,
        private readonly UsageRecorder $usage,
    ) {
    }

    /** @param list<array{role:string,content:string}> $messages */
    public function run(string $taskKey, array $messages, DataClassification $inputClassification): AiResponse
    {
        $route = $this->routes->find($taskKey);
        if ($route === null || $route->candidates === []) {
            throw new AiProviderException(AiErrorKind::NotConfigured, 'router', $taskKey);
        }

        $last = null;
        foreach ($route->candidates as $index => $candidate) {
            $isFallback = $index > 0;

            if (! $candidate->providerMaxClassification->allows($inputClassification)) {
                $last = new AiProviderException(AiErrorKind::PolicyDenied, $candidate->providerKey, 'data classification');
                $this->usage->record($taskKey, $candidate->providerKey, $candidate->modelId, 'error', $last->kind->value, $isFallback, null, null, null);
                continue;
            }

            try {
                $response = $this->adapters->forProvider($candidate->providerKey)->chat(new AiRequest(
                    modelId: $candidate->modelId,
                    messages: $messages,
                    timeoutMs: $route->timeoutMs,
                    maxOutputTokens: $route->maxOutputTokens,
                    jsonOutput: $route->jsonOutput,
                ));
                $this->usage->record($taskKey, $candidate->providerKey, $candidate->modelId, 'ok', null, $isFallback, $response->latencyMs, $response->tokensIn, $response->tokensOut);

                return $isFallback ? $response->withFallbackUsed() : $response;
            } catch (AiProviderException $e) {
                $last = $e;
                $this->usage->record($taskKey, $candidate->providerKey, $candidate->modelId, 'error', $e->kind->value, $isFallback, null, null, null);
                if (! $e->kind->fallbackWorthTrying()) {
                    break;
                }
            }
        }

        throw $last ?? new AiProviderException(AiErrorKind::NotConfigured, 'router', $taskKey);
    }
}
