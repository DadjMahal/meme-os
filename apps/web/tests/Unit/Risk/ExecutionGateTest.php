<?php

declare(strict_types=1);


namespace Tests\Unit\Risk;

use App\Domain\Risk\Environment;
use App\Domain\Risk\ExecutionGate;
use App\Domain\Risk\GateInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExecutionGateTest extends TestCase
{
    /** @param array<string,mixed> $over */
    private function input(array $over = []): GateInput
    {
        return new GateInput(...array_merge([
            'environment' => Environment::Paper,
            'tokenRiskState' => 'ok',
            'quoteAgeUs' => 500_000,
            'maxQuoteAgeUs' => 2_000_000,
            'routeAvailable' => true,
            'amountIn' => '1000000',
            'minExecutableAmount' => '1000',
            'priceImpactBps' => 10,
            'maxPriceImpactBps' => 300,
            'withinDailyLossLimit' => true,
            'withinExposureLimit' => true,
            'dataFeedHealthy' => true,
            'clockSynchronized' => true,
            'riskServiceHealthy' => true,
        ], $over));
    }

    public function test_healthy_paper_order_is_allowed(): void
    {
        $this->assertTrue((new ExecutionGate(false))->evaluate($this->input())->allowed);
    }

    /** @param array<string,mixed> $over */
    #[DataProvider('blockingCases')]
    public function test_each_failed_check_blocks(array $over, string $expected): void
    {
        $decision = (new ExecutionGate(false))->evaluate($this->input($over));
        $this->assertFalse($decision->allowed);
        $this->assertContains($expected, $decision->reasons());
    }

    /** @return array<string,array{0:array<string,mixed>,1:string}> */
    public static function blockingCases(): array
    {
        return [
            'critical flag' => [['tokenRiskState' => 'critical'], 'contract_security:critical_flag'],
            'unknown risk is not safe' => [['tokenRiskState' => null], 'contract_security:unknown_state'],
            'route missing' => [['routeAvailable' => false], 'route:missing'],
            'stale quote' => [['quoteAgeUs' => 2_000_001], 'quote:stale'],
            'quote from future' => [['quoteAgeUs' => -1], 'quote:from_future'],
            'below minimum' => [['amountIn' => '999'], 'budget:below_executable_minimum'],
            'big numbers compare as integers' => [['amountIn' => '99999999999999999999', 'minExecutableAmount' => '100000000000000000000'], 'budget:below_executable_minimum'],
            'impact above limit' => [['priceImpactBps' => 301], 'price_impact:above_limit'],
            'daily loss reached' => [['withinDailyLossLimit' => false], 'daily_loss:limit_reached'],
            'exposure unknown' => [['withinExposureLimit' => null], 'exposure:unknown'],
            'feed gap' => [['dataFeedHealthy' => false], 'data_feed:gap_or_unknown'],
            'clock drift' => [['clockSynchronized' => null], 'clock:unsynchronized_or_unknown'],
            'risk service down' => [['riskServiceHealthy' => false], 'risk_service:unavailable'],
        ];
    }

    public function test_loss_limit_does_not_block_reducing_a_position(): void
    {
        $decision = (new ExecutionGate(false))->evaluate($this->input(['withinDailyLossLimit' => false, 'reducesRisk' => true]));
        $this->assertTrue($decision->allowed);
    }

    public function test_live_is_blocked_while_the_flag_is_off_even_with_role_and_approval(): void
    {
        $in = $this->input(['environment' => Environment::Live, 'actorMayApproveLive' => true, 'manualApprovalId' => 'appr-1']);
        $this->assertContains('live:disabled', (new ExecutionGate(false))->evaluate($in)->reasons());
    }

    public function test_live_needs_role_and_manual_approval_even_when_flag_is_on(): void
    {
        $reasons = (new ExecutionGate(true))->evaluate($this->input(['environment' => Environment::Live]))->reasons();
        $this->assertContains('live:role_not_permitted', $reasons);
        $this->assertContains('live:manual_approval_missing', $reasons);
    }
}
