<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use Eidos\Forms\Units\UnitConverter;
use Eidos\Forms\Units\UnitRegistry;
use Illuminate\Contracts\Validation\ValidationRule;

final readonly class UnitBounds implements ValidationRule
{
    /**
     * @param  list<string>  $allowedUnits
     * @param  array<string, int>  $displayPrecision
     */
    public function __construct(
        public string $dimension,
        public string $storageUnit,
        public array $allowedUnits,
        public int|float|null $minCanonical = null,
        public int|float|null $maxCanonical = null,
        public ?string $submittedUnit = null,
        public array $displayPrecision = [],
        public int $defaultDisplayPrecision = 2,
        public int|float|null $originalMinValue = null,
        public ?string $originalMinUnit = null,
        public int|float|null $originalMaxValue = null,
        public ?string $originalMaxUnit = null,
        public ?UnitRegistry $registry = null,
    ) {}

    public function withSubmittedUnit(?string $unit): self
    {
        return new self(
            dimension: $this->dimension,
            storageUnit: $this->storageUnit,
            allowedUnits: $this->allowedUnits,
            minCanonical: $this->minCanonical,
            maxCanonical: $this->maxCanonical,
            submittedUnit: $unit,
            displayPrecision: $this->displayPrecision,
            defaultDisplayPrecision: $this->defaultDisplayPrecision,
            originalMinValue: $this->originalMinValue,
            originalMinUnit: $this->originalMinUnit,
            originalMaxValue: $this->originalMaxValue,
            originalMaxUnit: $this->originalMaxUnit,
            registry: $this->registry,
        );
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && preg_match('/\A-?\d+(\.\d+)?\z/', $value) === 1)) {
            $fail($this->message(
                'form-builder::validation.unit.invalid_value',
                'Enter a valid numeric value.',
            ));

            return;
        }

        $canonical = (float) $value;
        if (! is_finite($canonical)) {
            $fail($this->message(
                'form-builder::validation.unit.invalid_value',
                'Enter a valid numeric value.',
            ));

            return;
        }

        $registry = $this->registry ?? UnitRegistry::default();

        if ($this->dimension === 'temperature' && UnitConverter::isBelowAbsoluteZero($canonical, $this->storageUnit, $registry)) {
            $fail($this->message(
                'form-builder::validation.unit.below_absolute_zero',
                'Temperature cannot be below absolute zero (0 K).',
            ));

            return;
        }

        $targetUnit = $this->resolveDisplayUnit();

        if ($this->minCanonical !== null && $canonical < ((float) $this->minCanonical - 1e-12)) {
            $formatted = $this->formatBound(
                canonical: (float) $this->minCanonical,
                originalValue: $this->originalMinValue,
                originalUnit: $this->originalMinUnit,
                targetUnit: $targetUnit,
                registry: $registry,
            );
            $fail($this->message(
                'form-builder::validation.unit.min',
                'Must be at least :min :unit.',
                ['min' => $formatted['value'], 'unit' => $formatted['symbol']],
            ));
        }

        if ($this->maxCanonical !== null && $canonical > ((float) $this->maxCanonical + 1e-12)) {
            $formatted = $this->formatBound(
                canonical: (float) $this->maxCanonical,
                originalValue: $this->originalMaxValue,
                originalUnit: $this->originalMaxUnit,
                targetUnit: $targetUnit,
                registry: $registry,
            );
            $fail($this->message(
                'form-builder::validation.unit.max',
                'Must be at most :max :unit.',
                ['max' => $formatted['value'], 'unit' => $formatted['symbol']],
            ));
        }
    }

    private function resolveDisplayUnit(): string
    {
        if ($this->submittedUnit !== null && in_array($this->submittedUnit, $this->allowedUnits, true)) {
            return $this->submittedUnit;
        }

        return $this->storageUnit;
    }

    /**
     * @return array{value: string, symbol: string}
     */
    private function formatBound(
        float $canonical,
        int|float|null $originalValue,
        ?string $originalUnit,
        string $targetUnit,
        UnitRegistry $registry,
    ): array {
        $unitDef = $registry->requireUnit($this->dimension, $targetUnit);

        if ($originalValue !== null && $originalUnit === $targetUnit) {
            $number = (float) $originalValue;
        } else {
            $precision = $this->displayPrecision[$targetUnit] ?? $this->defaultDisplayPrecision;
            $number = (float) UnitConverter::convertAndRound(
                $canonical,
                $this->storageUnit,
                $targetUnit,
                $precision,
                $this->dimension,
                $registry,
            );
        }

        $formatted = rtrim(rtrim(sprintf('%.10F', $number), '0'), '.');
        if ($formatted === '' || $formatted === '-0') {
            $formatted = '0';
        }

        return [
            'value' => $formatted,
            'symbol' => $unitDef->symbol,
        ];
    }

    /**
     * @param  array<string, int|float|string>  $replace
     */
    private function message(string $key, string $fallback, array $replace = []): string
    {
        try {
            if (function_exists('trans')) {
                $translated = trans($key, $replace);
                if (is_string($translated) && $translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly outside Laravel translator context.
        }

        $message = $fallback;
        foreach ($replace as $name => $val) {
            $message = str_replace(':'.$name, (string) $val, $message);
        }

        return $message;
    }
}
