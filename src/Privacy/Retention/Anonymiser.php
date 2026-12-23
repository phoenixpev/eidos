<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use Closure;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Support\KeyDerivation;
use InvalidArgumentException;

final class Anonymiser
{
    public const MODE_NULL = 'null';

    public const MODE_GENERALISE = 'generalise';

    public const MODE_HASH = 'hash';

    public const MODE_CUSTOM = 'custom';

    /** @var (Closure(mixed, PiiCategoryContract|null): mixed)|null */
    private readonly ?Closure $callback;

    /**
     * @param  (Closure(mixed, PiiCategoryContract|null): mixed)|null  $callback
     */
    private function __construct(
        public readonly string $mode,
        ?Closure $callback = null,
    ) {
        $this->callback = $callback;
    }

    public static function null(): self
    {
        return new self(self::MODE_NULL);
    }

    public static function generalise(): self
    {
        return new self(self::MODE_GENERALISE);
    }

    public static function hash(): self
    {
        return new self(self::MODE_HASH);
    }

    /**
     * @param  callable(mixed, PiiCategoryContract|null): mixed  $callback
     */
    public static function custom(callable $callback): self
    {
        return new self(self::MODE_CUSTOM, Closure::fromCallable($callback));
    }

    public static function fromString(string $mode): self
    {
        return match (strtolower(trim($mode))) {
            self::MODE_NULL, '' => self::null(),
            self::MODE_GENERALISE, 'generalize' => self::generalise(),
            self::MODE_HASH => self::hash(),
            default => throw new InvalidArgumentException("Unknown anonymiser mode [{$mode}]."),
        };
    }

    public function apply(mixed $value, ?PiiCategoryContract $category = null): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($this->mode === self::MODE_CUSTOM && $this->callback !== null) {
            return ($this->callback)($value, $category);
        }

        if ($this->mode === self::MODE_HASH) {
            if (! is_scalar($value)) {
                return null;
            }

            $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
            $prefix = ($category?->key() ?? 'value').':';

            return hash_hmac('sha256', $prefix.strtolower(trim((string) $value)), $key);
        }

        if ($this->mode === self::MODE_GENERALISE) {
            return $this->generaliseValue($value, $category);
        }

        return null;
    }

    private function generaliseValue(mixed $value, ?PiiCategoryContract $category): mixed
    {
        $categoryKey = $category?->key();

        if ($categoryKey === PiiCategory::DateOfBirth->value && is_string($value)) {
            if (preg_match('/(\d{4})/', $value, $matches) === 1) {
                return "{$matches[1]}-01-01";
            }

            return null;
        }

        if ($categoryKey === PiiCategory::PostalAddress->value) {
            if (is_array($value)) {
                $country = isset($value['country']) && is_string($value['country']) ? $value['country'] : null;
                $rawPostcode = isset($value['postal_code']) && is_string($value['postal_code'])
                    ? $value['postal_code']
                    : (isset($value['postcode']) && is_string($value['postcode']) ? $value['postcode'] : null);
                $segment = $rawPostcode !== null ? (preg_split('/[\s-]+/', trim($rawPostcode))[0] ?? null) : null;

                return array_filter([
                    'country' => $country,
                    'postal_prefix' => $segment !== '' ? $segment : null,
                ], static fn (?string $item): bool => $item !== null);
            }

            if (is_string($value) && trim($value) !== '') {
                $parts = preg_split('/\s+/', trim($value));

                return $parts !== false && $parts !== [] ? $parts[0] : null;
            }

            return null;
        }

        if ($categoryKey === PiiCategory::PreciseLocation->value && is_array($value)) {
            $lat = isset($value['lat']) && is_numeric($value['lat']) ? round((float) $value['lat'], 1) : null;
            $lng = isset($value['lng']) && is_numeric($value['lng'])
                ? round((float) $value['lng'], 1)
                : (isset($value['lon']) && is_numeric($value['lon']) ? round((float) $value['lon'], 1) : null);

            if ($lat === null && $lng === null) {
                return null;
            }

            return array_filter([
                'lat' => $lat,
                'lng' => $lng,
            ], static fn (?float $coord): bool => $coord !== null);
        }

        return null;
    }
}
