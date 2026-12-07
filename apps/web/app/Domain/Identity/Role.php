<?php

declare(strict_types=1);


namespace App\Domain\Identity;

/** Roles from spec 15.3. Ordered: a higher role includes everything below it. */
enum Role: string
{
    case Viewer = 'viewer';
    case Analyst = 'analyst';
    case StrategyEditor = 'strategy_editor';
    case Operator = 'operator';
    case Administrator = 'administrator';

    public function rank(): int
    {
        return match ($this) {
            self::Viewer => 10,
            self::Analyst => 20,
            self::StrategyEditor => 30,
            self::Operator => 40,
            self::Administrator => 50,
        };
    }

    public function atLeast(self $other): bool
    {
        return $this->rank() >= $other->rank();
    }
}
