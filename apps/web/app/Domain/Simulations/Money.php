<?php

declare(strict_types=1);

namespace App\Domain\Simulations;

/**
 * Decimal money helpers for the simulation readers (ADR-0005: no floats in values that are displayed).
 *
 * `paper_fills` stores a base amount and a quote amount per fill; a cost recorded in the *other* leg has to be
 * converted with the fill's own price. That conversion is integer division on big integers (bcmath), rounded once,
 * so the components of a cost breakdown add up to the same total every reader reports.
 */
final class Money
{
    private const SCALE = 1_000_000_000; // lamports per SOL

    /**
     * Lamports -> SOL as a fixed nine-decimal string.
     */
    public static function sol(string $lamports): string
    {
        $negative = str_starts_with($lamports, '-');
        $value = str_pad(ltrim($lamports, '-'), 10, '0', STR_PAD_LEFT);
        $whole = substr($value, 0, -9);
        $frac = substr($value, -9);

        return ($negative && $whole . $frac !== '0000000000' ? '-' : '') . $whole . '.' . $frac;
    }

    /**
     * Convert an amount recorded in the fill's base leg into quote lamports, using that fill's own ratio.
     *
     * A fill where either leg is zero has no price and therefore no conversion: it contributes 0, and the caller
     * still sees the unconverted legs it can trust.
     */
    public static function baseToQuote(string $baseAmount, string $quoteAmount, string $baseLeg): string
    {
        if ($baseLeg === '0' || $quoteAmount === '0') {
            return '0';
        }

        return bcdiv(bcmul($baseAmount, $quoteAmount, 0), $baseLeg, 0);
    }

    /** Quote-aware cost of one fill: the fee and the adverse buffer, both in quote lamports. */
    public static function fillCostInQuote(object $fill): string
    {
        $amountIn = (string) $fill->amount_in_used;
        $amountOut = (string) $fill->amount_out;

        if ((string) $fill->side === 'buy') {
            // Input is quote, output is base: the fee is already quote, the buffer has to be converted.
            $fee = (string) $fill->trading_fee_in;
            $buffer = self::baseToQuote((string) $fill->adverse_buffer_out, $amountIn, $amountOut);
        } else {
            // Input is base, output is quote: the mirror image.
            $fee = self::baseToQuote((string) $fill->trading_fee_in, $amountOut, $amountIn);
            $buffer = (string) $fill->adverse_buffer_out;
        }

        return bcadd($fee, $buffer, 0);
    }

    /**
     * The three charged components of one fill, in quote lamports, plus their total.
     *
     * Price impact is **not** a fourth component: `cpmm-v1` already applies it inside `amount_out`, so charging it
     * again here would double count. The reader says that in its note instead of inventing a row.
     *
     * @return array{dex_fee:string,buffer:string,network_fee:string,total:string}
     */
    public static function fillComponents(object $fill): array
    {
        $amountIn = (string) $fill->amount_in_used;
        $amountOut = (string) $fill->amount_out;

        [$fee, $buffer] = (string) $fill->side === 'buy'
            ? [(string) $fill->trading_fee_in, self::baseToQuote((string) $fill->adverse_buffer_out, $amountIn, $amountOut)]
            : [self::baseToQuote((string) $fill->trading_fee_in, $amountOut, $amountIn), (string) $fill->adverse_buffer_out];

        $network = (string) $fill->network_fee_native;

        return [
            'dex_fee' => $fee,
            'buffer' => $buffer,
            'network_fee' => $network,
            'total' => bcadd(bcadd($fee, $buffer, 0), $network, 0),
        ];
    }

    /** Basis points -> percent with one decimal, as a string. */
    public static function pct(int $numerator, int $denominator): ?string
    {
        if ($denominator <= 0) {
            return null;
        }

        return (string) round($numerator * 100 / $denominator, 1);
    }
}
