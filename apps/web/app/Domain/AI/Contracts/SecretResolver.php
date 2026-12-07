<?php

declare(strict_types=1);


namespace App\Domain\AI\Contracts;

/** Turns a `secret_ref` stored in the DB into the secret value. The value must never be logged or persisted. */
interface SecretResolver
{
    public function resolve(string $secretRef): string;
}
