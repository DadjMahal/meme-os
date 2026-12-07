<?php

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Domain\Analytics\Agents\NumericGrounding;
use PHPUnit\Framework\TestCase;

final class NumericGroundingTest extends TestCase
{
    private const FACTS = ['f1' => ['new_pools_24h' => 412, 'change_pct' => '38.20'], 'f2' => ['token' => 'token:demo-4', 'safety' => 34, 'pnl_sol' => '-0.42']];

    public function test_text_using_only_fact_numbers_is_grounded(): void
    {
        self::assertSame([], NumericGrounding::ungrounded('New pools: 412 (+38.2%). token:demo-4 safety is 34; P&L -0.42 SOL.', self::FACTS));
    }

    public function test_invented_rounded_or_recomputed_numbers_are_reported(): void
    {
        self::assertSame(['40'], NumericGrounding::ungrounded('About 40% more pools.', self::FACTS));
        self::assertSame(['446'], NumericGrounding::ungrounded('412 pools plus 34 gives 446.', self::FACTS));
        self::assertSame(['38'], NumericGrounding::ungrounded('Up 38 percent.', self::FACTS));
    }

    public function test_canonical_forms(): void
    {
        self::assertSame(['1.5', '2.5', '7', '0', '0.5'], NumericGrounding::numbers('1,5 and 2.50 and 07 and 0 and 0.50'));
    }

    public function test_no_numbers_is_grounded(): void
    {
        self::assertSame([], NumericGrounding::ungrounded('Liquidity is thin; evidence is insufficient.', []));
    }
}
