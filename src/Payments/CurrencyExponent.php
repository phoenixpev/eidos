<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

final class CurrencyExponent
{
    /** @var array<string, int> */
    private const array EXPONENTS = [
        // Zero-decimal currencies (ISO 4217)
        'bif' => 0,
        'clp' => 0,
        'djf' => 0,
        'gnf' => 0,
        'isk' => 0,
        'jpy' => 0,
        'kmf' => 0,
        'krw' => 0,
        'pyg' => 0,
        'rwf' => 0,
        'ugx' => 0,
        'vnd' => 0,
        'vuv' => 0,
        'xaf' => 0,
        'xof' => 0,
        'xpf' => 0,
        // Three-decimal currencies
        'bhd' => 3,
        'iqd' => 3,
        'jod' => 3,
        'kwd' => 3,
        'lyd' => 3,
        'omr' => 3,
        'tnd' => 3,
        // Four-decimal currencies
        'clf' => 4,
    ];

    /** @var array<string, string> */
    private const array SYMBOLS = [
        'gbp' => '£',
        'eur' => '€',
        'usd' => '$',
        'jpy' => '¥',
        'krw' => '₩',
        'cad' => 'CA$',
        'aud' => 'A$',
        'chf' => 'CHF ',
        'inr' => '₹',
    ];

    public static function for(string $currency): int
    {
        return self::EXPONENTS[strtolower(trim($currency))] ?? 2;
    }

    public static function toMinor(int|float $major, string $currency): int
    {
        $exponent = self::for($currency);
        $roundedMajor = round((float) $major, $exponent, PHP_ROUND_HALF_UP);
        $multiplier = 10 ** $exponent;

        return (int) round($roundedMajor * $multiplier, 0, PHP_ROUND_HALF_UP);
    }

    public static function formatMinor(int $minor, string $currency): string
    {
        $code = strtolower(trim($currency));
        $exponent = self::for($code);
        $negative = $minor < 0;
        $absMinor = abs($minor);
        $major = $exponent > 0 ? $absMinor / (10 ** $exponent) : (float) $absMinor;
        $symbol = self::SYMBOLS[$code] ?? (strtoupper($code).' ');

        return ($negative ? '-' : '').$symbol.number_format($major, $exponent, '.', ',');
    }
}
