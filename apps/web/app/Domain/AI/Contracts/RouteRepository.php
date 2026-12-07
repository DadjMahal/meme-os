<?php

declare(strict_types=1);


namespace App\Domain\AI\Contracts;

use App\Domain\AI\Dto\ResolvedRoute;

interface RouteRepository
{
    /** Returns null when the task has no enabled route. */
    public function find(string $taskKey): ?ResolvedRoute;
}
