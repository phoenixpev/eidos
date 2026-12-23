<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Contracts\ContextualNormalizesWireValue;
use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Eidos\Forms\Support\NormalizationContext;
use Eidos\Forms\Support\WireNormalizationFailure;
use Eidos\Forms\Units\UnitConverter;
use Eidos\Forms\Units\UnitRegistry;
use Eidos\Forms\Validation\Rules\UnitBounds;

class UnitNumberInput extends AbstractField implements ContextualNormalizesWireValue
{
    protected ?string $dimension = null;

    /** @var list<string> */
    protected array $units = [];

    protected ?string $storageUnit = null;

    protected ?string $displayUnit = null;

    /** @var array{path: string, map: array<string, string>}|null */
    protected ?array $displayUnitFrom = null;

    /** @var array<string, int> */
    protected array $precisionMap = [];

    protected int $defaultPrecision = 2;

    protected int $storagePrecision = 2;

    /** @var array{value: int|float, unit: ?string}|null */
    protected ?array $minSpec = null;

    /** @var array{value: int|float, unit: ?string}|null */
    protected ?array $maxSpec = null;

    protected bool $rememberUnit = false;

    protected ?UnitRegistry $registry = null;

    public function getComponent(): string
    {
        return 'unit-number';
    }

    public function dimension(string $dimension): static
    {
        $this->dimension = $dimension;

        return $this;
    }

    /**
     * @param  list<string>  $units
     */
    public function units(array $units): static
    {
        $this->units = array_values(array_unique($units));

        return $this;
    }

    public function storageUnit(string $unit): static
    {
        $this->storageUnit = $unit;

        return $this;
    }

    public function displayUnit(string $unit): static
    {
        $this->displayUnit = $unit;

        return $this;
    }

    /**
     * @param  array<string, string>  $map
     */
    public function displayUnitFrom(string $path, array $map): static
    {
        $normalizedPath = $this->validateSafeFieldPath($path, 'displayUnitFrom');
        $this->displayUnitFrom = [
            'path' => $normalizedPath,
            'map' => $map,
        ];

        return $this;
    }

    /**
     * @param  int|array<string, int>  $precision
     */
    public function precision(int|array $precision): static
    {
        if (is_int($precision)) {
            $this->defaultPrecision = max(0, $precision);

            return $this;
        }

        foreach ($precision as $unit => $decimals) {
            $this->precisionMap[$unit] = max(0, $decimals);
        }

        return $this;
    }

    public function storagePrecision(int $decimals): static
    {
        $this->storagePrecision = max(0, $decimals);

        return $this;
    }

    public function min(int|float $value, ?string $unit = null): static
    {
        $this->minSpec = ['value' => $value, 'unit' => $unit];

        return $this;
    }

    public function max(int|float $value, ?string $unit = null): static
    {
        $this->maxSpec = ['value' => $value, 'unit' => $unit];

        return $this;
    }

    public function rememberUnit(bool $remember = true): static
    {
        $this->rememberUnit = $remember;

        return $this;
    }

    public function usingRegistry(UnitRegistry $registry): static
    {
        $this->registry = $registry;

        return $this;
    }

    public function getDimension(): ?string
    {
        return $this->dimension;
    }

    /**
     * @return list<string>
     */
    public function getUnits(): array
    {
        return $this->units;
    }

    public function getStorageUnit(): ?string
    {
        return $this->resolveStorageUnit();
    }

    public function getDisplayUnit(): ?string
    {
        return $this->displayUnit ?? ($this->units[0] ?? $this->resolveStorageUnit());
    }

    public function shouldRememberUnit(): bool
    {
        return $this->rememberUnit;
    }

    public function assertValidConfiguration(): void
    {
        $registry = $this->registry ?? UnitRegistry::default();

        if ($this->dimension === null || ! $registry->hasDimension($this->dimension)) {
            throw new InvalidFieldConfigurationException(
                "UnitNumberInput [{$this->name}] requires a registered dimension."
            );
        }

        if ($this->units === []) {
            throw new InvalidFieldConfigurationException(
                "UnitNumberInput [{$this->name}] requires at least one offered unit."
            );
        }

        foreach ($this->units as $unit) {
            $registry->requireUnit($this->dimension, $unit);
        }

        $storageUnit = $this->resolveStorageUnit();
        if ($storageUnit === null) {
            throw new InvalidFieldConfigurationException(
                "UnitNumberInput [{$this->name}] requires a valid storageUnit for dimension [{$this->dimension}]."
            );
        }
        $registry->requireUnit($this->dimension, $storageUnit);

        if ($this->displayUnit !== null) {
            $registry->requireUnit($this->dimension, $this->displayUnit);
        }

        if ($this->displayUnitFrom !== null) {
            foreach ($this->displayUnitFrom['map'] as $mappedUnit) {
                $registry->requireUnit($this->dimension, $mappedUnit);
            }
        }

        $minCanonical = $this->resolveBoundCanonical($this->minSpec, $storageUnit, $registry);
        $maxCanonical = $this->resolveBoundCanonical($this->maxSpec, $storageUnit, $registry);

        if ($minCanonical !== null && $maxCanonical !== null && $minCanonical > $maxCanonical) {
            throw new InvalidFieldConfigurationException(
                "UnitNumberInput [{$this->name}] min bound cannot exceed max bound."
            );
        }
    }

    public function normalizeWireValueWithContext(mixed $wire, NormalizationContext $context): mixed
    {
        $this->assertValidConfiguration();

        if ($wire === null || $wire === '') {
            return null;
        }

        $registry = $this->registry ?? UnitRegistry::default();
        $dimension = $this->dimension ?? '';
        $storageUnit = $this->resolveStorageUnit() ?? '';

        if (is_int($wire) || is_float($wire)) {
            $floatValue = (float) $wire;
            if (! is_finite($floatValue)) {
                return new WireNormalizationFailure('form-builder::validation.unit.invalid_value', original: $wire);
            }

            if ($dimension === 'temperature' && UnitConverter::isBelowAbsoluteZero($floatValue, $storageUnit, $registry)) {
                return new WireNormalizationFailure('form-builder::validation.unit.below_absolute_zero', original: $wire);
            }

            $context->setMeta('unit', $storageUnit);

            return UnitConverter::roundHalfUp($floatValue, $this->storagePrecision);
        }

        if (! is_array($wire)) {
            return new WireNormalizationFailure('form-builder::validation.unit.invalid_value', original: $wire);
        }

        $rawValue = $wire['value'] ?? null;
        if ($rawValue === null || $rawValue === '') {
            return null;
        }

        $unit = $wire['unit'] ?? null;
        if (! is_string($unit) || ! in_array($unit, $this->units, true)) {
            return new WireNormalizationFailure('form-builder::validation.unit.invalid_unit', original: $wire);
        }

        $numericValue = $this->parseDotDecimal($rawValue);
        if ($numericValue === null) {
            return new WireNormalizationFailure('form-builder::validation.unit.invalid_value', original: $wire);
        }

        if ($dimension === 'temperature' && UnitConverter::isBelowAbsoluteZero($numericValue, $unit, $registry)) {
            return new WireNormalizationFailure('form-builder::validation.unit.below_absolute_zero', original: $wire);
        }

        $context->setMeta('unit', $unit);

        return UnitConverter::convertAndRound(
            value: $numericValue,
            fromUnit: $unit,
            toUnit: $storageUnit,
            precision: $this->storagePrecision,
            dimension: $dimension,
            registry: $registry,
        );
    }

    public function toWireValue(mixed $canonical, NormalizationContext $context): mixed
    {
        $this->assertValidConfiguration();

        if ($canonical === null || $canonical === '') {
            return null;
        }

        if (! is_int($canonical) && ! is_float($canonical) && ! (is_string($canonical) && preg_match('/\A-?\d+(\.\d+)?\z/', $canonical) === 1)) {
            return null;
        }

        $registry = $this->registry ?? UnitRegistry::default();
        $dimension = $this->dimension ?? '';
        $storageUnit = $this->resolveStorageUnit() ?? '';
        $targetUnit = $this->resolveDisplayUnitFromContext($context);
        $displayPrecision = $this->precisionMap[$targetUnit] ?? $this->defaultPrecision;

        $converted = UnitConverter::convertAndRound(
            value: (float) $canonical,
            fromUnit: $storageUnit,
            toUnit: $targetUnit,
            precision: $displayPrecision,
            dimension: $dimension,
            registry: $registry,
        );

        return [
            'value' => $converted,
            'unit' => $targetUnit,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $this->assertValidConfiguration();

        $rules = parent::getRules($state);
        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        $registry = $this->registry ?? UnitRegistry::default();
        $dimension = $this->dimension ?? '';
        $storageUnit = $this->resolveStorageUnit() ?? '';
        $minCanonical = $this->resolveBoundCanonical($this->minSpec, $storageUnit, $registry);
        $maxCanonical = $this->resolveBoundCanonical($this->maxSpec, $storageUnit, $registry);

        $rules[] = new UnitBounds(
            dimension: $dimension,
            storageUnit: $storageUnit,
            allowedUnits: $this->units,
            minCanonical: $minCanonical,
            maxCanonical: $maxCanonical,
            submittedUnit: $this->displayUnit ?? $storageUnit,
            displayPrecision: $this->precisionMap,
            defaultDisplayPrecision: $this->defaultPrecision,
            originalMinValue: $this->minSpec['value'] ?? null,
            originalMinUnit: $this->minSpec !== null ? ($this->minSpec['unit'] ?? $storageUnit) : null,
            originalMaxValue: $this->maxSpec['value'] ?? null,
            originalMaxUnit: $this->maxSpec !== null ? ($this->maxSpec['unit'] ?? $storageUnit) : null,
            registry: $registry,
        );

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $this->assertValidConfiguration();

        $registry = $this->registry ?? UnitRegistry::default();
        $dimension = $this->dimension ?? '';
        $storageUnitKey = $this->resolveStorageUnit() ?? '';
        $storageDef = $registry->requireUnit($dimension, $storageUnitKey);

        $offered = [];
        $precision = [];
        foreach ($this->units as $unitKey) {
            $offered[] = $registry->requireUnit($dimension, $unitKey)->toArray();
            $precision[$unitKey] = $this->precisionMap[$unitKey] ?? $this->defaultPrecision;
        }

        return [
            'unitNumber' => [
                'dimension' => $dimension,
                'units' => $offered,
                'storageUnit' => $storageDef->toArray(),
                'displayUnit' => $this->displayUnit ?? $this->units[0],
                'displayUnitFrom' => $this->displayUnitFrom,
                'precision' => $precision,
                'storagePrecision' => $this->storagePrecision,
                'min' => $this->resolveBoundCanonical($this->minSpec, $storageUnitKey, $registry),
                'max' => $this->resolveBoundCanonical($this->maxSpec, $storageUnitKey, $registry),
                'rememberUnit' => $this->rememberUnit,
            ],
        ];
    }

    private function resolveStorageUnit(): ?string
    {
        if ($this->storageUnit !== null) {
            return $this->storageUnit;
        }

        if ($this->dimension === null) {
            return null;
        }

        $registry = $this->registry ?? UnitRegistry::default();

        return $registry->baseUnitKey($this->dimension) ?? ($this->units[0] ?? null);
    }

    private function resolveDisplayUnitFromContext(NormalizationContext $context): string
    {
        if ($this->displayUnitFrom !== null) {
            $sourceValue = $context->state($this->displayUnitFrom['path']);
            if (is_string($sourceValue) && isset($this->displayUnitFrom['map'][$sourceValue])) {
                $mapped = $this->displayUnitFrom['map'][$sourceValue];
                if (in_array($mapped, $this->units, true)) {
                    return $mapped;
                }
            }
        }

        return $this->displayUnit ?? $this->units[0];
    }

    /**
     * @param  array{value: int|float, unit: ?string}|null  $spec
     */
    private function resolveBoundCanonical(?array $spec, string $storageUnit, UnitRegistry $registry): ?float
    {
        if ($spec === null) {
            return null;
        }

        $fromUnit = $spec['unit'] ?? $storageUnit;
        $dimension = $this->dimension ?? '';

        return UnitConverter::convert(
            value: (float) $spec['value'],
            fromUnit: $fromUnit,
            toUnit: $storageUnit,
            dimension: $dimension,
            registry: $registry,
        );
    }

    private function parseDotDecimal(mixed $raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            $float = (float) $raw;

            return is_finite($float) ? $float : null;
        }

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if (preg_match('/\A-?\d+(\.\d+)?\z/', $trimmed) !== 1) {
            return null;
        }

        $float = (float) $trimmed;

        return is_finite($float) ? $float : null;
    }
}
