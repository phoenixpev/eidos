<?php

declare(strict_types=1);

namespace Eidos\Forms\Units;

use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use InvalidArgumentException;

final class UnitConverter
{
    public const ABSOLUTE_ZERO_EPSILON = 1e-9;

    public static function convert(
        float $value,
        string $fromUnit,
        string $toUnit,
        ?string $dimension = null,
        ?UnitRegistry $registry = null,
    ): float {
        if (! is_finite($value)) {
            throw new InvalidFieldConfigurationException('Unit conversion value must be a finite number.');
        }

        $units = $registry ?? UnitRegistry::default();
        $from = $dimension !== null ? $units->requireUnit($dimension, $fromUnit) : $units->find($fromUnit);
        $to = $dimension !== null ? $units->requireUnit($dimension, $toUnit) : $units->find($toUnit);

        if ($from === null) {
            throw new InvalidFieldConfigurationException("Unknown source unit [{$fromUnit}].");
        }

        if ($to === null) {
            throw new InvalidFieldConfigurationException("Unknown target unit [{$toUnit}].");
        }

        if ($from->dimension !== $to->dimension) {
            throw new InvalidFieldConfigurationException(
                "Cannot convert unit [{$fromUnit}] ({$from->dimension}) to [{$toUnit}] ({$to->dimension})."
            );
        }

        $base = $from->toBase($value);
        if ($from->dimension === 'temperature' && $base < -self::ABSOLUTE_ZERO_EPSILON) {
            throw new InvalidArgumentException('validation.unit.below_absolute_zero');
        }

        if ($from->key === $to->key) {
            return $value == 0.0 ? 0.0 : $value;
        }

        $converted = $to->fromBase($base);

        return $converted == 0.0 ? 0.0 : $converted;
    }

    public static function convertAndRound(
        float $value,
        string $fromUnit,
        string $toUnit,
        int $precision,
        ?string $dimension = null,
        ?UnitRegistry $registry = null,
    ): int|float {
        $converted = self::convert($value, $fromUnit, $toUnit, $dimension, $registry);

        return self::roundHalfUp($converted, $precision);
    }

    public static function roundHalfUp(float $value, int $precision): int|float
    {
        $decimals = max(0, $precision);
        $rounded = round($value, $decimals, PHP_ROUND_HALF_UP);

        if ($decimals === 0) {
            $int = (int) $rounded;

            return $int === 0 ? 0 : $int;
        }

        return $rounded == 0.0 ? 0.0 : $rounded;
    }

    public static function isBelowAbsoluteZero(
        float $value,
        string $unit,
        ?UnitRegistry $registry = null,
    ): bool {
        $units = $registry ?? UnitRegistry::default();
        $definition = $units->get('temperature', $unit);
        if ($definition === null) {
            return false;
        }

        return $definition->toBase($value) < -self::ABSOLUTE_ZERO_EPSILON;
    }
}
