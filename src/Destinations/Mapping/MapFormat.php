<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Mapping;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

final readonly class MapFormat
{
    private function __construct(
        public string $type,
        public ?string $format = null,
        public ?int $decimals = null,
        public ?string $currency = null,
    ) {}

    public static function date(string $format = 'Y-m-d'): self
    {
        if (trim($format) === '') {
            throw new InvalidArgumentException('Date format cannot be empty.');
        }

        return new self(type: 'date', format: $format);
    }

    public static function number(int $decimals = 2): self
    {
        return new self(type: 'number', decimals: max(0, min(10, $decimals)));
    }

    public static function currency(string $currency = 'USD', int $decimals = 2): self
    {
        return new self(type: 'currency', decimals: max(0, min(10, $decimals)), currency: strtoupper(trim($currency)));
    }

    public static function json(): self
    {
        return new self(type: 'json');
    }

    public function apply(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return match ($this->type) {
            'date' => $this->applyDate($value),
            'number' => is_numeric($value) ? number_format((float) $value, $this->decimals ?? 2, '.', '') : $value,
            'currency' => is_numeric($value)
                ? trim(($this->currency ?? 'USD').' '.number_format((float) $value, $this->decimals ?? 2, '.', ''))
                : $value,
            'json' => is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            default => $value,
        };
    }

    /**
     * @return array{type: string, format?: string, decimals?: int, currency?: string}
     */
    public function toArray(): array
    {
        $spec = ['type' => $this->type];

        if ($this->format !== null) {
            $spec['format'] = $this->format;
        }

        if ($this->decimals !== null) {
            $spec['decimals'] = $this->decimals;
        }

        if ($this->currency !== null) {
            $spec['currency'] = $this->currency;
        }

        return $spec;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public static function fromArray(array $spec): self
    {
        $type = $spec['type'] ?? null;
        if (! is_string($type)) {
            throw new InvalidArgumentException('MapFormat spec requires a string [type].');
        }

        return match ($type) {
            'date' => self::date(is_string($spec['format'] ?? null) ? $spec['format'] : 'Y-m-d'),
            'number' => self::number(is_int($spec['decimals'] ?? null) ? $spec['decimals'] : 2),
            'currency' => self::currency(
                is_string($spec['currency'] ?? null) ? $spec['currency'] : 'USD',
                is_int($spec['decimals'] ?? null) ? $spec['decimals'] : 2,
            ),
            'json' => self::json(),
            default => throw new InvalidArgumentException("Unsupported MapFormat type [{$type}]."),
        };
    }

    private function applyDate(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        try {
            return CarbonImmutable::parse($value)->format($this->format ?? 'Y-m-d');
        } catch (Throwable) {
            return $value;
        }
    }
}
