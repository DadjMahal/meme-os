<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Agents;

/**
 * Spec 13.1: AI is never the source of a number. Every numeric token in an agent's text must
 * already be present in the fact sheet that deterministic code computed for it.
 *
 * Deliberately strict and dumb: no rounding tolerance, no unit conversion, no arithmetic. If the
 * model writes "about 40%" and the fact sheet says 38.2, the output is rejected - the model was
 * asked to interpret, not to recompute. False rejections cost one retry; a false accept puts an
 * invented figure in front of a person making a money decision.
 */
final class NumericGrounding
{
    /**
     * @param array<mixed> $facts
     * @return list<string> numeric tokens of $text that are absent from $facts (empty = grounded)
     */
    public static function ungrounded(string $text, array $facts): array
    {
        $allowed = array_flip(self::numbers(json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));

        return array_values(array_filter(self::numbers($text), static fn (string $n): bool => ! isset($allowed[$n])));
    }

    /** @return list<string> canonical numeric tokens: sign dropped, "1,5" -> "1.5", "2.50" -> "2.5", "07" -> "7" */
    public static function numbers(string $text): array
    {
        preg_match_all('/\d+(?:[.,]\d+)?/', $text, $m);
        $out = [];
        foreach ($m[0] as $raw) {
            $n = str_replace(',', '.', $raw);
            if (str_contains($n, '.')) {
                $n = rtrim(rtrim($n, '0'), '.');
            }
            $n = ltrim($n, '0');
            if ($n === '' || $n[0] === '.') {
                $n = '0' . $n;
            }
            $out[$n] = true;
        }

        return array_map('strval', array_keys($out));
    }
}
