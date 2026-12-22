<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

/**
 * ECMAScript-identical shortest round-trip number canonicalization, decimal-string
 * half-away-from-zero rounding, and locale-data.json formatting (never intl/NumberFormatter).
 */
final class Numbers
{
    public static function normalizeZero(int|float $value): float
    {
        $float = (float) $value;

        return $float == 0.0 ? 0.0 : $float;
    }

    /**
     * Produce a string matching ECMAScript Number.prototype.toString() (E10 §0.7).
     */
    public static function toCanonicalString(int|float $value): string
    {
        $float = (float) $value;
        if (! is_finite($float)) {
            return '';
        }

        if ($float == 0.0) {
            return '0';
        }

        $negative = $float < 0.0;
        $abs = abs($float);

        $prevPrecision = ini_get('serialize_precision');
        if ($prevPrecision !== '-1') {
            ini_set('serialize_precision', '-1');
        }

        try {
            $encoded = json_encode($abs);
        } finally {
            if ($prevPrecision !== false && $prevPrecision !== '-1') {
                ini_set('serialize_precision', $prevPrecision);
            }
        }

        if (! is_string($encoded) || $encoded === '') {
            return '';
        }

        $parts = self::decomposeDecimal($encoded);
        $sig = $parts['digits'];
        $pointIndex = $parts['pointIndex'];

        if ($sig === '0') {
            return '0';
        }

        $k = strlen($sig);
        $n = $pointIndex;

        if ($k <= $n && $n <= 21) {
            $body = $sig.str_repeat('0', $n - $k);
        } elseif ($n > 0 && $n <= 21) {
            $body = substr($sig, 0, $n).'.'.substr($sig, $n);
        } elseif ($n > -6 && $n <= 0) {
            $body = '0.'.str_repeat('0', -$n).$sig;
        } else {
            $exp = $n - 1;
            $expSign = $exp >= 0 ? '+' : '-';
            $expStr = $expSign.abs($exp);
            $body = $k === 1
                ? $sig.'e'.$expStr
                : substr($sig, 0, 1).'.'.substr($sig, 1).'e'.$expStr;
        }

        return $negative ? '-'.$body : $body;
    }

    /**
     * Round a number using decimal-string half-away-from-zero semantics (E10 §5.3).
     * Precision is truncated toward zero and clamped to [-15, 15].
     */
    public static function round(float $value, float|int $precision = 0): ?float
    {
        if (! is_finite($value) || ! is_finite((float) $precision)) {
            return null;
        }

        $p = self::clampPrecision($precision);
        $roundedStr = self::roundHalfAwayFromZeroString($value, $p, padDecimals: false);
        $parsed = (float) $roundedStr;

        if (! is_finite($parsed)) {
            return null;
        }

        return self::normalizeZero($parsed);
    }

    /**
     * Format a number using decimal-string half-away-from-zero rounding and locale-data.json grouping.
     */
    public static function format(
        float $value,
        float|int $decimals = 0,
        ?string $locale = null,
        ?LocaleData $localeData = null,
    ): string {
        if (! is_finite($value) || ! is_finite((float) $decimals)) {
            return '';
        }

        $p = self::clampPrecision($decimals);
        $displayDecimals = max(0, $p);
        $roundedStr = self::roundHalfAwayFromZeroString($value, $p, padDecimals: true);

        $negative = str_starts_with($roundedStr, '-');
        $unsigned = $negative ? substr($roundedStr, 1) : $roundedStr;

        $dotPos = strpos($unsigned, '.');
        if ($dotPos === false) {
            $intPart = $unsigned;
            $fracPart = $displayDecimals > 0 ? str_repeat('0', $displayDecimals) : '';
        } else {
            $intPart = substr($unsigned, 0, $dotPos);
            $fracPart = substr($unsigned, $dotPos + 1);
            if (strlen($fracPart) < $displayDecimals) {
                $fracPart .= str_repeat('0', $displayDecimals - strlen($fracPart));
            }
        }

        $meta = ($localeData ?? LocaleData::default())->resolve($locale ?? 'en');
        $grouped = self::groupDigits($intPart, $meta['grouping'], $meta['group']);
        $formatted = $fracPart !== '' ? $grouped.$meta['decimal'].$fracPart : $grouped;

        return $negative && ! self::isAllZero($intPart.$fracPart) ? '-'.$formatted : $formatted;
    }

    /**
     * Return the decimal string obtained by rounding `$value` half-away-from-zero at `$precision`.
     */
    public static function roundHalfAwayFromZeroString(float $value, int $precision, bool $padDecimals = true): string
    {
        $p = max(-15, min(15, $precision));

        if ($value == 0.0) {
            return $padDecimals && $p > 0 ? '0.'.str_repeat('0', $p) : '0';
        }

        $canonical = self::toCanonicalString($value);
        if ($canonical === '' || $canonical === '0') {
            return $padDecimals && $p > 0 ? '0.'.str_repeat('0', $p) : '0';
        }

        $negative = str_starts_with($canonical, '-');
        $unsigned = $negative ? substr($canonical, 1) : $canonical;
        $decomposed = self::decomposeDecimal($unsigned);
        $digits = $decomposed['digits'];
        $pointIndex = $decomposed['pointIndex'];

        $cut = $pointIndex + $p;

        if ($cut < 0) {
            return $padDecimals && $p > 0 ? '0.'.str_repeat('0', $p) : '0';
        }

        if ($cut < strlen($digits)) {
            $roundDigit = (int) $digits[$cut];
            $kept = substr($digits, 0, $cut);

            if ($roundDigit >= 5) {
                if ($kept === '') {
                    $kept = '1';
                    $pointIndex = -$p + 1;
                } else {
                    $carry = 1;
                    $chars = str_split($kept);
                    for ($i = count($chars) - 1; $i >= 0 && $carry > 0; $i--) {
                        $sum = (int) $chars[$i] + $carry;
                        if ($sum >= 10) {
                            $chars[$i] = '0';
                            $carry = 1;
                        } else {
                            $chars[$i] = (string) $sum;
                            $carry = 0;
                        }
                    }
                    $kept = implode('', $chars);
                    if ($carry > 0) {
                        $kept = '1'.$kept;
                        $pointIndex++;
                    }
                }
            }

            $digits = $kept;
        }

        // Normalize leading zeros while keeping pointIndex accurate.
        $digits = ltrim($digits, '0');
        if ($digits === '' || self::isAllZero($digits)) {
            return $padDecimals && $p > 0 ? '0.'.str_repeat('0', $p) : '0';
        }

        if ($p <= 0) {
            $totalIntDigits = $pointIndex;
            if ($totalIntDigits <= 0) {
                return '0';
            }
            if (strlen($digits) < $totalIntDigits) {
                $digits .= str_repeat('0', $totalIntDigits - strlen($digits));
            }
            $intOnly = substr($digits, 0, $totalIntDigits);
            $intOnly = ltrim($intOnly, '0');
            if ($intOnly === '') {
                return '0';
            }

            return $negative ? '-'.$intOnly : $intOnly;
        }

        // $p > 0
        if ($pointIndex <= 0) {
            $frac = str_repeat('0', -$pointIndex).$digits;
            $intPart = '0';
        } elseif ($pointIndex >= strlen($digits)) {
            $intPart = $digits.str_repeat('0', $pointIndex - strlen($digits));
            $frac = '';
        } else {
            $intPart = substr($digits, 0, $pointIndex);
            $frac = substr($digits, $pointIndex);
        }

        if ($padDecimals) {
            if (strlen($frac) < $p) {
                $frac .= str_repeat('0', $p - strlen($frac));
            } elseif (strlen($frac) > $p) {
                $frac = substr($frac, 0, $p);
            }
        } else {
            $frac = rtrim($frac, '0');
        }

        $body = $frac !== '' ? $intPart.'.'.$frac : $intPart;
        if (self::isAllZero(str_replace('.', '', $body))) {
            return $padDecimals && $p > 0 ? '0.'.str_repeat('0', $p) : '0';
        }

        return $negative ? '-'.$body : $body;
    }

    /**
     * Decompose an unsigned decimal or scientific string into significant digits (no leading/trailing zeros)
     * and `pointIndex` such that value = (0.digits) * 10^pointIndex.
     *
     * @return array{digits: string, pointIndex: int}
     */
    private static function decomposeDecimal(string $unsigned): array
    {
        $exp = 0;
        $mantissa = $unsigned;

        $ePos = stripos($unsigned, 'e');
        if ($ePos !== false) {
            $mantissa = substr($unsigned, 0, $ePos);
            $exp = (int) substr($unsigned, $ePos + 1);
        }

        $dotPos = strpos($mantissa, '.');
        if ($dotPos === false) {
            $rawDigits = $mantissa;
            $pointIndex = strlen($mantissa) + $exp;
        } else {
            $rawDigits = substr($mantissa, 0, $dotPos).substr($mantissa, $dotPos + 1);
            $pointIndex = $dotPos + $exp;
        }

        $leadingTrimmed = ltrim($rawDigits, '0');
        if ($leadingTrimmed === '') {
            return ['digits' => '0', 'pointIndex' => 0];
        }

        $droppedLeading = strlen($rawDigits) - strlen($leadingTrimmed);
        $pointIndex -= $droppedLeading;

        $sig = rtrim($leadingTrimmed, '0');

        return ['digits' => $sig, 'pointIndex' => $pointIndex];
    }

    /**
     * @param  list<int>  $grouping
     */
    private static function groupDigits(string $digits, array $grouping, string $separator): string
    {
        $len = strlen($digits);
        if ($separator === '' || $len <= 0 || $grouping === []) {
            return $digits;
        }

        $groups = [];
        $remaining = $len;
        $groupIndex = 0;

        while ($remaining > 0) {
            $size = $grouping[$groupIndex] ?? $grouping[count($grouping) - 1];
            if ($size <= 0 || $remaining <= $size) {
                $groups[] = substr($digits, 0, $remaining);
                break;
            }

            $groups[] = substr($digits, $remaining - $size, $size);
            $remaining -= $size;

            if ($groupIndex < count($grouping) - 1) {
                $groupIndex++;
            }
        }

        return implode($separator, array_reverse($groups));
    }

    private static function clampPrecision(float|int $precision): int
    {
        $float = (float) $precision;
        $truncated = $float >= 0.0 ? floor($float) : ceil($float);

        return (int) max(-15.0, min(15.0, $truncated));
    }

    private static function isAllZero(string $digits): bool
    {
        return trim($digits, '0') === '';
    }
}
