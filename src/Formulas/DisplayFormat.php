<?php

declare(strict_types=1);

namespace Eidos\Forms\Formulas;

use Eidos\Forms\Engine\Dates;
use Eidos\Forms\Engine\LocaleData;
use Eidos\Forms\Engine\Numbers;
use Eidos\Forms\Engine\Values;
use JsonSerializable;

/**
 * Display formatter for `Calculated` fields (E10 §5.6).
 * Uses LocaleData/Numbers/Dates exclusively — never PHP NumberFormatter/intl.
 */
final class DisplayFormat implements JsonSerializable
{
    /**
     * @param  'number'|'percent'|'date'|'text'  $kind
     */
    private function __construct(
        private readonly string $kind,
        private readonly int $decimals = 2,
        private readonly string $pattern = 'yyyy-MM-dd',
        private ?string $prefix = null,
        private ?string $suffix = null,
        private ?string $locale = null,
    ) {}

    public static function number(int $decimals = 2, ?string $prefix = null, ?string $suffix = null, ?string $locale = null): self
    {
        return new self(
            kind: 'number',
            decimals: max(0, min(15, $decimals)),
            prefix: $prefix,
            suffix: $suffix,
            locale: $locale,
        );
    }

    public static function percent(int $decimals = 1, ?string $locale = null): self
    {
        return new self(
            kind: 'percent',
            decimals: max(0, min(15, $decimals)),
            locale: $locale,
        );
    }

    public static function date(string $pattern = 'yyyy-MM-dd', ?string $locale = null): self
    {
        Dates::validateFormatPattern($pattern);

        return new self(
            kind: 'date',
            pattern: $pattern,
            locale: $locale,
        );
    }

    public static function text(): self
    {
        return new self(kind: 'text');
    }

    public function prefix(?string $prefix): self
    {
        $clone = clone $this;
        $clone->prefix = $prefix;

        return $clone;
    }

    public function suffix(?string $suffix): self
    {
        $clone = clone $this;
        $clone->suffix = $suffix;

        return $clone;
    }

    public function locale(?string $locale): self
    {
        $clone = clone $this;
        $clone->locale = $locale;

        return $clone;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function format(
        mixed $value,
        string $timezone = 'UTC',
        string $defaultLocale = 'en',
        int $nowMs = 0,
        ?LocaleData $localeData = null,
    ): ?string {
        if ($value === null) {
            return null;
        }

        $resolvedLocale = $this->locale !== null && $this->locale !== '' ? $this->locale : $defaultLocale;
        $data = $localeData ?? LocaleData::default();

        if ($this->kind === 'number') {
            $num = Values::toNumber($value);
            if ($num === null) {
                return null;
            }
            $formatted = Numbers::format($num, $this->decimals, $resolvedLocale, $data);

            return ($this->prefix ?? '').$formatted.($this->suffix ?? '');
        }

        if ($this->kind === 'percent') {
            $num = Values::toNumber($value);
            if ($num === null) {
                return null;
            }
            $formatted = Numbers::format($num * 100.0, $this->decimals, $resolvedLocale, $data);

            return $formatted.'%';
        }

        if ($this->kind === 'date') {
            return Dates::formatDate(
                value: $value,
                pattern: $this->pattern,
                locale: $resolvedLocale,
                timezone: $timezone,
                nowMs: $nowMs,
                localeData: $data,
            );
        }

        return Values::canonicalString($value);
    }

    /**
     * @return array<string, string|int|null>
     */
    public function toArray(): array
    {
        return match ($this->kind) {
            'number' => [
                'kind' => 'number',
                'decimals' => $this->decimals,
                'prefix' => $this->prefix,
                'suffix' => $this->suffix,
                'locale' => $this->locale,
            ],
            'percent' => [
                'kind' => 'percent',
                'decimals' => $this->decimals,
                'locale' => $this->locale,
            ],
            'date' => [
                'kind' => 'date',
                'pattern' => $this->pattern,
                'locale' => $this->locale,
            ],
            'text' => [
                'kind' => 'text',
            ],
        };
    }

    /**
     * @return array<string, string|int|null>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
