<?php

declare(strict_types=1);


namespace App\Domain\Risk;

/**
 * Everything the gate needs, as plain facts. `null` means UNKNOWN and is treated as a failure:
 * missing data is never "no risk" (spec 14.2, 15.2). Amounts are non-negative integer strings.
 */
final readonly class GateInput
{
    public function __construct(
        public Environment $environment,
        public ?string $tokenRiskState,          // ok | warning | critical | unknown | null
        public ?int $quoteAgeUs,
        public int $maxQuoteAgeUs,
        public ?bool $routeAvailable,
        public ?string $amountIn,
        public ?string $minExecutableAmount,
        public ?int $priceImpactBps,
        public int $maxPriceImpactBps,
        public ?bool $withinDailyLossLimit,
        public ?bool $withinExposureLimit,
        public ?bool $dataFeedHealthy,
        public ?bool $clockSynchronized,
        public ?bool $riskServiceHealthy,
        public bool $reducesRisk = false,         // closing / reducing an open position
        public ?string $manualApprovalId = null,  // live only
        public bool $actorMayApproveLive = false, // live only
    ) {
    }
}
