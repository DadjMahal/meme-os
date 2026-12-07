<?php

declare(strict_types=1);


namespace App\Domain\AI;

use RuntimeException;

/** Message must never contain prompts, response bodies or keys (spec 12.1). */
final class AiProviderException extends RuntimeException
{
    public function __construct(public readonly AiErrorKind $kind, public readonly string $providerKey, string $message = '')
    {
        parent::__construct(sprintf('[%s] %s %s', $providerKey, $kind->value, $message));
    }
}
