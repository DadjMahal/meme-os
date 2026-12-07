<?php

declare(strict_types=1);


namespace App\Domain\AI\Dto;

use App\Domain\AI\DataClassification;

final readonly class RouteCandidate
{
    public function __construct(
        public string $providerKey,
        public string $modelId,
        public DataClassification $providerMaxClassification,
    ) {
    }
}
