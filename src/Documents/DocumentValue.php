<?php

declare(strict_types=1);

namespace Eidos\Forms\Documents;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\PathResolver;
use InvalidArgumentException;
use NumberFormatter;

final readonly class DocumentValue
{
    public const string TYPE_PATH = 'path';

    public const string TYPE_DATE = 'date';

    public const string TYPE_MONEY = 'money';

    public const string TYPE_LABEL = 'label';

    public const string TYPE_CHECKBOX = 'checkbox';

    public const string TYPE_SENSITIVE = 'sensitive';

    public const string TYPE_LITERAL = 'literal';

    private function __construct(
        public string $type,
        public string $path = '',
        public ?string $format = null,
        public ?string $currency = null,
        public ?string $locale = null,
        public mixed $equals = true,
        public string $onValue = 'Yes',
        public string $offValue = '',
        public ?string $literal = null,
    ) {}

    public static function path(string $path): self
    {
        return new self(type: self::TYPE_PATH, path: self::assertPath($path));
    }

    public static function date(string $path, string $format = 'Y-m-d', ?string $locale = null): self
    {
        return new self(
            type: self::TYPE_DATE,
            path: self::assertPath($path),
            format: trim($format) !== '' ? trim($format) : 'Y-m-d',
            locale: $locale !== null && trim($locale) !== '' ? trim($locale) : null,
        );
    }

    public static function money(string $path, string $currency = 'GBP', ?string $locale = null): self
    {
        $normalizedCurrency = strtoupper(trim($currency));
        if (preg_match('/\A[A-Z]{3}\z/', $normalizedCurrency) !== 1) {
            throw new InvalidArgumentException("Invalid ISO-4217 currency code [{$currency}].");
        }

        return new self(
            type: self::TYPE_MONEY,
            path: self::assertPath($path),
            currency: $normalizedCurrency,
            locale: $locale !== null && trim($locale) !== '' ? trim($locale) : null,
        );
    }

    public static function label(string $path): self
    {
        return new self(type: self::TYPE_LABEL, path: self::assertPath($path));
    }

    public static function checkbox(string $path, mixed $equals = true, string $on = '1', string $off = ''): self
    {
        return new self(
            type: self::TYPE_CHECKBOX,
            path: self::assertPath($path),
            equals: $equals,
            onValue: $on,
            offValue: $off,
        );
    }

    public static function sensitive(string $path): self
    {
        return new self(type: self::TYPE_SENSITIVE, path: self::assertPath($path));
    }

    public static function literal(string $value): self
    {
        return new self(type: self::TYPE_LITERAL, literal: $value);
    }

    public function allowsSensitive(): bool
    {
        return $this->type === self::TYPE_SENSITIVE;
    }

    /**
     * Format this descriptor against submission values and display snapshots into a plain string.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $displaySnapshot
     */
    public function format(
        array $values,
        array $displaySnapshot,
        FormSubmission $submission,
        ?string $locale = null,
    ): string {
        if ($this->type === self::TYPE_LITERAL) {
            return $this->literal ?? '';
        }

        $effectiveLocale = $this->locale ?? $locale ?? $submission->locale ?? 'en';
        $raw = PathResolver::get($values, $this->path);

        return match ($this->type) {
            self::TYPE_DATE => $this->formatDate($raw, $effectiveLocale),
            self::TYPE_MONEY => $this->formatMoney($raw, $effectiveLocale),
            self::TYPE_LABEL => $this->formatLabel($raw, $displaySnapshot),
            self::TYPE_CHECKBOX => $this->matchesCheckbox($raw) ? $this->onValue : $this->offValue,
            default => self::stringify($raw),
        };
    }

    public static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $str = self::stringify($item);
                if ($str !== '') {
                    $parts[] = $str;
                }
            }

            return implode(', ', $parts);
        }

        return '';
    }

    private function formatDate(mixed $raw, string $locale): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }

        try {
            $date = $raw instanceof DateTimeInterface
                ? CarbonImmutable::instance($raw)
                : (is_string($raw) ? CarbonImmutable::parse($raw) : null);
        } catch (\Throwable) {
            return self::stringify($raw);
        }

        if ($date === null) {
            return '';
        }

        $localized = $locale !== '' ? $date->locale($locale) : $date;
        if (! $localized instanceof CarbonImmutable) {
            $localized = $date;
        }
        $pattern = $this->format ?? 'Y-m-d';

        // Support Moment/Carbon isoFormat tokens (e.g. 'D MMMM YYYY') as well as PHP date() patterns.
        if (str_contains($pattern, 'YYYY') || str_contains($pattern, 'MMMM') || str_contains($pattern, 'DD')) {
            return $localized->isoFormat($pattern);
        }

        return $localized->format($pattern);
    }

    private function formatMoney(mixed $raw, string $locale): string
    {
        if ($raw === null || $raw === '' || ! is_numeric($raw)) {
            return '';
        }

        $amount = (float) $raw;
        $currency = $this->currency ?? 'GBP';

        if (class_exists(NumberFormatter::class)) {
            $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
            $formatted = $formatter->formatCurrency($amount, $currency);
            if (is_string($formatted) && $formatted !== '') {
                return $formatted;
            }
        }

        $symbol = match ($currency) {
            'GBP' => '£',
            'USD' => '$',
            'EUR' => '€',
            'JPY' => '¥',
            default => $currency.' ',
        };

        $decimals = in_array($currency, ['JPY', 'KRW'], true) ? 0 : 2;

        return $symbol.number_format($amount, $decimals);
    }

    /**
     * @param  array<string, mixed>  $displaySnapshot
     */
    private function formatLabel(mixed $raw, array $displaySnapshot): string
    {
        $fromSnapshot = PathResolver::get($displaySnapshot, $this->path);
        if (is_array($fromSnapshot)) {
            if (isset($fromSnapshot['label']) && is_string($fromSnapshot['label'])) {
                return $fromSnapshot['label'];
            }

            if (isset($fromSnapshot['display']) && is_string($fromSnapshot['display'])) {
                return $fromSnapshot['display'];
            }

            return self::stringify($fromSnapshot);
        }

        if (is_string($fromSnapshot) && $fromSnapshot !== '') {
            return $fromSnapshot;
        }

        return self::stringify($raw);
    }

    private function matchesCheckbox(mixed $raw): bool
    {
        if (is_array($raw)) {
            return in_array($this->equals, $raw, true);
        }

        return $raw === $this->equals;
    }

    private static function assertPath(string $path): string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Document value field path must be a non-empty string without control characters.');
        }

        return $trimmed;
    }
}
