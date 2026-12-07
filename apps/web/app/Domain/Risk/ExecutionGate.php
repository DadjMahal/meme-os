<?php

declare(strict_types=1);


namespace App\Domain\Risk;

/**
 * Deterministic execution safety gate (spec 15.2). FAIL CLOSED: anything unknown blocks.
 *
 * This class is intentionally framework-free and AI-free (spec 13.1): it is plain code with
 * exhaustive unit tests. An AI model can explain a decision, never make or override one.
 * PROTECTED PATH - changes require lead review.
 */
final class ExecutionGate
{
    public function __construct(private readonly bool $liveExecutionEnabled)
    {
    }

    public function evaluate(GateInput $in): GateDecision
    {
        $blocks = [];
        $block = static function (string $check, string $reason) use (&$blocks): void {
            $blocks[] = ['check' => $check, 'reason' => $reason];
        };

        // 1. Contract / security critical flag -> block order.
        if ($in->tokenRiskState === 'critical') {
            $block('contract_security', 'critical_flag');
        } elseif ($in->tokenRiskState !== 'ok' && $in->tokenRiskState !== 'warning') {
            $block('contract_security', 'unknown_state');
        }

        // 2. Quote stale / route missing.
        if ($in->routeAvailable !== true) {
            $block('route', $in->routeAvailable === null ? 'unknown' : 'missing');
        }
        if ($in->quoteAgeUs === null) {
            $block('quote', 'unknown_age');
        } elseif ($in->quoteAgeUs < 0) {
            $block('quote', 'from_future');
        } elseif ($in->quoteAgeUs > $in->maxQuoteAgeUs) {
            $block('quote', 'stale');
        }

        // 3. Budget below executable minimum -> non-executable, never silently rounded.
        if ($in->amountIn === null || $in->minExecutableAmount === null) {
            $block('budget', 'unknown_minimum');
        } elseif (self::lessThan($in->amountIn, $in->minExecutableAmount)) {
            $block('budget', 'below_executable_minimum');
        }

        // 4. Price impact / slippage above limit.
        if ($in->priceImpactBps === null) {
            $block('price_impact', 'unknown');
        } elseif ($in->priceImpactBps > $in->maxPriceImpactBps) {
            $block('price_impact', 'above_limit');
        }

        // 5. Daily loss / exposure: block NEW risk, keep safe management of open positions possible.
        if (! $in->reducesRisk) {
            if ($in->withinDailyLossLimit !== true) {
                $block('daily_loss', $in->withinDailyLossLimit === null ? 'unknown' : 'limit_reached');
            }
            if ($in->withinExposureLimit !== true) {
                $block('exposure', $in->withinExposureLimit === null ? 'unknown' : 'limit_reached');
            }
        }

        // 6. Data feed gap / clock unsynchronized -> strategy disabled until recovery.
        if ($in->dataFeedHealthy !== true) {
            $block('data_feed', 'gap_or_unknown');
        }
        if ($in->clockSynchronized !== true) {
            $block('clock', 'unsynchronized_or_unknown');
        }

        // 7. Risk service unavailable -> fail closed.
        if ($in->riskServiceHealthy !== true) {
            $block('risk_service', 'unavailable');
        }

        // 8. Live execution: off by default; needs flag + role + manual approval (spec 15.1, 18.4).
        if ($in->environment === Environment::Live) {
            if (! $this->liveExecutionEnabled) {
                $block('live', 'disabled');
            }
            if (! $in->actorMayApproveLive) {
                $block('live', 'role_not_permitted');
            }
            if ($in->manualApprovalId === null || $in->manualApprovalId === '') {
                $block('live', 'manual_approval_missing');
            }
        }

        return new GateDecision($blocks === [], $blocks);
    }

    /** Compare two non-negative integer strings without floats or extensions. */
    private static function lessThan(string $a, string $b): bool
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if (strlen($a) !== strlen($b)) {
            return strlen($a) < strlen($b);
        }

        return strcmp($a, $b) < 0;
    }
}
