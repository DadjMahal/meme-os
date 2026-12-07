<?php

declare(strict_types=1);


namespace App\Domain\AI\Contracts;

interface AdapterFactory
{
    public function forProvider(string $providerKey): AiProviderAdapter;
}
