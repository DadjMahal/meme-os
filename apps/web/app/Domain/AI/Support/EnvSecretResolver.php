<?php

declare(strict_types=1);


namespace App\Domain\AI\Support;

use App\Domain\AI\Contracts\SecretResolver;
use RuntimeException;

/** LOCAL DEV ONLY. secret_ref format: "env:NAME". Production resolver is task S-002 (ADR-0007). */
final class EnvSecretResolver implements SecretResolver
{
    public function resolve(string $secretRef): string
    {
        if (! str_starts_with($secretRef, 'env:')) {
            throw new RuntimeException('Unsupported secret_ref scheme.');
        }
        $value = getenv(substr($secretRef, 4));
        if ($value === false || $value === '') {
            throw new RuntimeException('Secret is not available.'); // do not echo the reference name
        }

        return $value;
    }
}
