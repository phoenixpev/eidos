<?php

declare(strict_types=1);

namespace Eidos\Forms\Duplicates;

use Eidos\Forms\Contracts\DuplicateMatcherContract;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class Matcher implements DuplicateMatcherContract
{
    /** @var list<string> */
    private const ALLOWED_ALGORITHMS = ['jaro_winkler', 'levenshtein'];

    private const MAX_FUZZY_LENGTH = 512;

    /**
     * @param  array<string, float>  $weights
     */
    private function __construct(
        private readonly string $type,
        private readonly float $threshold = 1.0,
        private readonly bool $canonicalizeGmail = false,
        private readonly ?string $algorithm = null,
        private readonly array $weights = [],
    ) {}

    public static function exact(): self
    {
        return new self(type: 'exact', threshold: 1.0);
    }

    public static function normalized(): self
    {
        return new self(type: 'normalized', threshold: 1.0);
    }

    public static function normalizedEmail(bool $canonicalizeGmail = false): self
    {
        return new self(
            type: 'normalized_email',
            threshold: 1.0,
            canonicalizeGmail: $canonicalizeGmail,
        );
    }

    public static function phone(): self
    {
        return new self(type: 'phone', threshold: 1.0);
    }

    /**
     * @param  array<string, int|float>  $weights
     */
    public static function fuzzy(
        float $threshold = 0.9,
        string $algorithm = 'jaro_winkler',
        array $weights = [],
    ): self {
        if (! is_finite($threshold) || $threshold < 0.0 || $threshold > 1.0) {
            throw new InvalidArgumentException('Fuzzy matcher threshold must be a finite number between 0.0 and 1.0.');
        }

        $normalizedAlgo = strtolower(trim($algorithm));
        if (! in_array($normalizedAlgo, self::ALLOWED_ALGORITHMS, true)) {
            throw new InvalidArgumentException("Unsupported fuzzy algorithm [{$algorithm}]. Expected jaro_winkler or levenshtein.");
        }

        $normalizedWeights = [];
        foreach ($weights as $field => $weight) {
            $floatWeight = (float) $weight;
            if (! is_finite($floatWeight) || $floatWeight <= 0.0) {
                throw new InvalidArgumentException("Fuzzy weight for field [{$field}] must be a positive finite number.");
            }

            $normalizedWeights[$field] = $floatWeight;
        }

        return new self(
            type: 'fuzzy',
            threshold: $threshold,
            algorithm: $normalizedAlgo,
            weights: $normalizedWeights,
        );
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getThreshold(): float
    {
        return $this->threshold;
    }

    public function getAlgorithm(): ?string
    {
        return $this->algorithm;
    }

    public function isFuzzy(): bool
    {
        return $this->type === 'fuzzy';
    }

    public function canonicalizesGmail(): bool
    {
        return $this->canonicalizeGmail;
    }

    /**
     * @return array<string, float>
     */
    public function getWeights(): array
    {
        return $this->weights;
    }

    public function normalize(string $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($this->type === 'exact') {
            return $value;
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return $value;
        }

        $raw = (string) $value;

        return match ($this->type) {
            'normalized', 'fuzzy' => $this->normalizeText($raw),
            'normalized_email' => $this->normalizeEmail($raw),
            'phone' => $this->normalizePhone($raw),
            default => $raw,
        };
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public function similarity(array $a, array $b): float
    {
        if ($a === []) {
            return 0.0;
        }

        if ($this->type !== 'fuzzy') {
            foreach ($a as $field => $value) {
                if ($value === null || $value === '') {
                    return 0.0;
                }

                if (! array_key_exists($field, $b) || $b[$field] !== $value) {
                    return 0.0;
                }
            }

            return 1.0;
        }

        $weightedSum = 0.0;
        $totalWeight = 0.0;

        foreach ($a as $field => $leftRaw) {
            $rightRaw = $b[$field] ?? null;
            $left = $this->stringifyForFuzzy($leftRaw);
            $right = $this->stringifyForFuzzy($rightRaw);

            if ($left === '' && $right === '') {
                continue;
            }

            $weight = $this->weights[$field] ?? 1.0;
            $totalWeight += $weight;

            if ($left === '' || $right === '') {
                continue;
            }

            $fieldScore = $this->algorithm === 'levenshtein'
                ? $this->levenshteinSimilarity($left, $right)
                : $this->jaroWinklerSimilarity($left, $right);

            $weightedSum += $fieldScore * $weight;
        }

        if ($totalWeight <= 0.0) {
            return 0.0;
        }

        return max(0.0, min(1.0, $weightedSum / $totalWeight));
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public function matches(array $a, array $b): bool
    {
        return $this->similarity($a, $b) >= $this->threshold;
    }

    private function normalizeText(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        $lowered = mb_strtolower($trimmed, 'UTF-8');
        $squished = Str::squish($lowered);

        return Str::ascii($squished);
    }

    private function normalizeEmail(string $value): string
    {
        $normalized = mb_strtolower(trim($value), 'UTF-8');
        if (! $this->canonicalizeGmail || ! str_contains($normalized, '@')) {
            return $normalized;
        }

        $atPos = strrpos($normalized, '@');
        if ($atPos === false) {
            return $normalized;
        }

        $local = substr($normalized, 0, $atPos);
        $domain = substr($normalized, $atPos + 1);

        if ($domain !== 'gmail.com' && $domain !== 'googlemail.com') {
            return $normalized;
        }

        $plusPos = strpos($local, '+');
        if ($plusPos !== false) {
            $local = substr($local, 0, $plusPos);
        }

        $local = str_replace('.', '', $local);

        return $local.'@gmail.com';
    }

    private function normalizePhone(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        $e164 = $this->normalizePhoneWithLibphonenumber($trimmed);
        if ($e164 !== null) {
            return $e164;
        }

        $hasPlus = str_starts_with($trimmed, '+');
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        if ($digits === '') {
            return '';
        }

        if (! $hasPlus && str_starts_with($digits, '00') && strlen($digits) > 4) {
            return '+'.substr($digits, 2);
        }

        return $hasPlus ? '+'.$digits : $digits;
    }

    private function normalizePhoneWithLibphonenumber(string $raw): ?string
    {
        $utilClass = 'libphonenumber\\PhoneNumberUtil';
        $formatClass = 'libphonenumber\\PhoneNumberFormat';

        if (
            ! class_exists($utilClass)
            || ! class_exists($formatClass)
            || ! is_callable([$utilClass, 'getInstance'])
            || ! defined($formatClass.'::E164')
        ) {
            return null;
        }

        $util = call_user_func([$utilClass, 'getInstance']);
        if (! is_object($util) || ! method_exists($util, 'parse') || ! method_exists($util, 'format')) {
            return null;
        }

        try {
            $parsed = $util->parse($raw, null);
            if (! is_object($parsed)) {
                return null;
            }

            $formatted = $util->format($parsed, constant($formatClass.'::E164'));

            return is_string($formatted) && $formatted !== '' ? $formatted : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function stringifyForFuzzy(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            return $this->normalizeText(mb_substr($value, 0, self::MAX_FUZZY_LENGTH, 'UTF-8'));
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    private function jaroWinklerSimilarity(string $s1, string $s2): float
    {
        if ($s1 === $s2) {
            return 1.0;
        }

        $chars1 = mb_str_split($s1, 1, 'UTF-8');
        $chars2 = mb_str_split($s2, 1, 'UTF-8');
        $len1 = count($chars1);
        $len2 = count($chars2);

        if ($len1 === 0 || $len2 === 0) {
            return 0.0;
        }

        $matchDistance = max(0, intdiv(max($len1, $len2), 2) - 1);
        $s1Matches = array_fill(0, $len1, false);
        $s2Matches = array_fill(0, $len2, false);
        $matches = 0;

        for ($i = 0; $i < $len1; $i++) {
            $start = max(0, $i - $matchDistance);
            $end = min($i + $matchDistance + 1, $len2);

            for ($j = $start; $j < $end; $j++) {
                if ($s2Matches[$j] || $chars1[$i] !== $chars2[$j]) {
                    continue;
                }

                $s1Matches[$i] = true;
                $s2Matches[$j] = true;
                $matches++;
                break;
            }
        }

        if ($matches === 0) {
            return 0.0;
        }

        $transpositions = 0;
        $k = 0;

        for ($i = 0; $i < $len1; $i++) {
            if (! $s1Matches[$i]) {
                continue;
            }

            while (! $s2Matches[$k]) {
                $k++;
            }

            if ($chars1[$i] !== $chars2[$k]) {
                $transpositions++;
            }

            $k++;
        }

        $jaro = (
            ($matches / $len1)
            + ($matches / $len2)
            + (($matches - ($transpositions / 2)) / $matches)
        ) / 3.0;

        $prefix = 0;
        $maxPrefix = min(4, $len1, $len2);
        for ($i = 0; $i < $maxPrefix; $i++) {
            if ($chars1[$i] !== $chars2[$i]) {
                break;
            }

            $prefix++;
        }

        return min(1.0, $jaro + ($prefix * 0.1 * (1.0 - $jaro)));
    }

    private function levenshteinSimilarity(string $s1, string $s2): float
    {
        if ($s1 === $s2) {
            return 1.0;
        }

        if (
            strlen($s1) <= 255
            && strlen($s2) <= 255
            && mb_check_encoding($s1, 'ASCII')
            && mb_check_encoding($s2, 'ASCII')
        ) {
            $maxLen = max(strlen($s1), strlen($s2));
            if ($maxLen === 0) {
                return 1.0;
            }

            $distance = levenshtein($s1, $s2);

            return $distance >= 0 ? max(0.0, 1.0 - ($distance / $maxLen)) : 0.0;
        }

        $chars1 = mb_str_split($s1, 1, 'UTF-8');
        $chars2 = mb_str_split($s2, 1, 'UTF-8');
        $len1 = count($chars1);
        $len2 = count($chars2);
        $maxLen = max($len1, $len2);

        if ($maxLen === 0) {
            return 1.0;
        }

        if ($len1 === 0 || $len2 === 0) {
            return 0.0;
        }

        $previous = range(0, $len2);
        for ($i = 1; $i <= $len1; $i++) {
            $current = [$i];
            for ($j = 1; $j <= $len2; $j++) {
                $cost = $chars1[$i - 1] === $chars2[$j - 1] ? 0 : 1;
                $current[$j] = min(
                    $previous[$j] + 1,
                    $current[$j - 1] + 1,
                    $previous[$j - 1] + $cost,
                );
            }

            $previous = $current;
        }

        return max(0.0, 1.0 - ($previous[$len2] / $maxLen));
    }
}
