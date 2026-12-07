<?php

declare(strict_types=1);


namespace App\Domain\Shared;

use Illuminate\Support\Str;

/**
 * Per-request / per-job context that must travel with every audit record and bus message.
 * Bound as a scoped singleton in MemeOsServiceProvider; filled by AssignCorrelationId middleware.
 */
final class RequestContext
{
    public string $correlationId;
    public ?string $actorId = null;
    public ?string $actorRole = null;

    public function __construct()
    {
        $this->correlationId = (string) Str::uuid();
    }
}
