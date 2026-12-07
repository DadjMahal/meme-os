<?php

declare(strict_types=1);


namespace App\Domain\Risk;

final readonly class GateDecision
{
    /** @param list<array{check:string,reason:string}> $blocks */
    public function __construct(public bool $allowed, public array $blocks)
    {
    }

    /** @return list<string> */
    public function reasons(): array
    {
        return array_map(static fn (array $b): string => $b['check'] . ':' . $b['reason'], $this->blocks);
    }
}
