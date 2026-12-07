<?php

declare(strict_types=1);


namespace App\Domain\AI\Contracts;

use App\Domain\AI\Dto\AiRequest;
use App\Domain\AI\Dto\AiResponse;

/**
 * One implementation per provider TYPE (openai_compatible, omniroute, direct, local, cli).
 * Business code never depends on a concrete provider - only on TaskRouter (spec 2.4, 11).
 */
interface AiProviderAdapter
{
    /** @return list<string> model ids exactly as the provider reports them */
    public function listModels(): array;

    /** @throws \App\Domain\AI\AiProviderException */
    public function chat(AiRequest $request): AiResponse;
}
