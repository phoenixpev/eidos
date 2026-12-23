<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ContextualNormalizesWireValue;
use Eidos\Forms\Enums\DurationStorage;
use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Eidos\Forms\Support\CalendarUnitFormatter;
use Eidos\Forms\Support\NormalizationContext;
use Eidos\Forms\Support\WireNormalizationFailure;
use Illuminate\Container\Container;

class DurationInput extends AbstractField implements ContextualNormalizesWireValue
{
    /** @var list<string> */
    protected array $units = ['hours', 'minutes'];

    protected DurationStorage $storeAs = DurationStorage::Seconds;

    protected int|string|null $min = null;

    protected int|string|null $max = null;

    /** @var array<string, int> */
    protected array $steps = [];

    protected bool $normalizeOnBlur = false;

    public function getComponent(): string
    {
        return 'duration';
    }

    /**
     * @param  list<string>  $units
     */
    public function units(array $units): static
    {
        $normalized = [];
        foreach ($units as $unit) {
            if (! in_array($unit, CalendarUnitFormatter::DURATION_UNITS, true)) {
                throw new InvalidFieldConfigurationException("DurationInput [{$this->name}] does not support unit [{$unit}].");
            }

            if (! in_array($unit, $normalized, true)) {
                $normalized[] = $unit;
            }
        }

        if ($normalized === []) {
            throw new InvalidFieldConfigurationException("DurationInput [{$this->name}] requires at least one unit.");
        }

        $this->units = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getUnits(): array
    {
        return $this->units;
    }

    public function storeAs(DurationStorage|string $storage): static
    {
        $this->storeAs = is_string($storage)
            ? DurationStorage::from($storage)
            : $storage;

        return $this;
    }

    public function getStoreAs(): DurationStorage
    {
        return $this->storeAs;
    }

    public function min(int|string|null $min): static
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|string|null $max): static
    {
        $this->max = $max;

        return $this;
    }

    public function step(string $unit, int $step): static
    {
        if (! in_array($unit, CalendarUnitFormatter::DURATION_UNITS, true)) {
            throw new InvalidFieldConfigurationException("DurationInput [{$this->name}] does not support step unit [{$unit}].");
        }

        $this->steps[$unit] = max(1, $step);

        return $this;
    }

    public function normalizeOnBlur(bool $normalize = true): static
    {
        $this->normalizeOnBlur = $normalize;

        return $this;
    }

    public function shouldNormalizeOnBlur(): bool
    {
        return $this->normalizeOnBlur;
    }

    public function assertValidConfiguration(): void
    {
        if (
            $this->storeAs === DurationStorage::Seconds
            && (in_array('years', $this->units, true) || in_array('months', $this->units, true))
        ) {
            throw new InvalidFieldConfigurationException(
                "DurationInput [{$this->name}] cannot use DurationStorage::Seconds when units include 'years' or 'months'. Use DurationStorage::Iso8601."
            );
        }

        $minSeconds = $this->min !== null ? $this->boundToSeconds($this->min, 'min') : null;
        $maxSeconds = $this->max !== null ? $this->boundToSeconds($this->max, 'max') : null;

        if ($minSeconds !== null && $maxSeconds !== null && $minSeconds > $maxSeconds) {
            throw new InvalidFieldConfigurationException(
                "DurationInput [{$this->name}] min bound cannot exceed max bound."
            );
        }
    }

    public function normalizeWireValueWithContext(mixed $wire, NormalizationContext $context): mixed
    {
        $this->assertValidConfiguration();

        if ($wire === null || $wire === '') {
            return null;
        }

        $daySeconds = $this->daySeconds();

        if (is_int($wire) && $this->storeAs === DurationStorage::Seconds) {
            return $wire < 0
                ? new WireNormalizationFailure('form-builder::validation.duration.invalid', original: $wire)
                : $wire;
        }

        if (is_string($wire)) {
            $parsed = CalendarUnitFormatter::parseIsoDuration($wire);
            if ($parsed === null) {
                return new WireNormalizationFailure('form-builder::validation.duration.invalid', original: $wire);
            }

            $isZeroSeconds = count($parsed) === 1 && ($parsed['seconds'] ?? null) === 0;
            if (! $isZeroSeconds && $this->hasDisallowedUnit($parsed)) {
                return new WireNormalizationFailure('form-builder::validation.duration.invalid_unit', original: $wire);
            }

            return $this->partsToCanonical($parsed, $daySeconds);
        }

        if (! is_array($wire)) {
            return new WireNormalizationFailure('form-builder::validation.duration.invalid', original: $wire);
        }

        $parts = [];
        $hasAnyValue = false;

        foreach ($wire as $unit => $raw) {
            if (
                ! is_string($unit)
                || ! in_array($unit, $this->units, true)
                || ($this->storeAs === DurationStorage::Seconds && ($unit === 'years' || $unit === 'months'))
            ) {
                return new WireNormalizationFailure('form-builder::validation.duration.invalid_unit', original: $wire);
            }

            if ($raw === null || $raw === '') {
                continue;
            }

            $hasAnyValue = true;
            $intVal = $this->parseNonNegativeInt($raw);
            if ($intVal === null || $intVal > CalendarUnitFormatter::MAX_UNIT_VALUE) {
                return new WireNormalizationFailure('form-builder::validation.duration.invalid', original: $wire);
            }

            $parts[$unit] = $intVal;
        }

        if (! $hasAnyValue) {
            return null;
        }

        return $this->partsToCanonical($parts, $daySeconds);
    }

    public function toWireValue(mixed $canonical, NormalizationContext $context): mixed
    {
        if ($canonical === null || $canonical === '') {
            return null;
        }

        $daySeconds = $this->daySeconds();

        if (is_int($canonical)) {
            return CalendarUnitFormatter::secondsToParts($canonical, $this->units, $daySeconds);
        }

        if (is_string($canonical)) {
            $parsed = CalendarUnitFormatter::parseIsoDuration($canonical);
            if ($parsed === null) {
                return null;
            }

            return $this->normalizeOnBlur
                ? CalendarUnitFormatter::normalizeParts($parsed, $this->units, $daySeconds)
                : $parsed;
        }

        return null;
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

        $daySeconds = $this->daySeconds();
        $minSeconds = $this->min !== null ? $this->boundToSeconds($this->min, 'min') : null;
        $maxSeconds = $this->max !== null ? $this->boundToSeconds($this->max, 'max') : null;
        $storeAs = $this->storeAs;

        $rules[] = function (string $attribute, mixed $value, Closure $fail) use ($daySeconds, $minSeconds, $maxSeconds, $storeAs): void {
            if ($value === null || $value === '') {
                return;
            }

            if ($storeAs === DurationStorage::Seconds) {
                if (! is_int($value) || $value < 0) {
                    $fail($this->translate('form-builder::validation.duration.invalid', 'Enter a valid duration.'));

                    return;
                }
                $seconds = $value;
            } else {
                if (! is_string($value)) {
                    $fail($this->translate('form-builder::validation.duration.invalid', 'Enter a valid duration.'));

                    return;
                }
                $parsed = CalendarUnitFormatter::parseIsoDuration($value);
                if ($parsed === null) {
                    $fail($this->translate('form-builder::validation.duration.invalid', 'Enter a valid duration.'));

                    return;
                }
                $seconds = CalendarUnitFormatter::toComparableSeconds($parsed, $daySeconds);
            }

            if ($minSeconds !== null && $seconds < $minSeconds) {
                $fail($this->translate('form-builder::validation.duration.min', 'The duration is shorter than the minimum allowed.'));
            }

            if ($maxSeconds !== null && $seconds > $maxSeconds) {
                $fail($this->translate('form-builder::validation.duration.max', 'The duration exceeds the maximum allowed.'));
            }
        };

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $this->assertValidConfiguration();

        return [
            'duration' => [
                'units' => $this->units,
                'storeAs' => $this->storeAs->value,
                'min' => $this->min,
                'max' => $this->max,
                'steps' => $this->steps,
                'normalizeOnBlur' => $this->normalizeOnBlur,
            ],
        ];
    }

    /**
     * @param  array<string, int>  $parts
     */
    private function hasDisallowedUnit(array $parts): bool
    {
        foreach (array_keys($parts) as $unit) {
            if (! in_array($unit, $this->units, true)) {
                return true;
            }

            if ($this->storeAs === DurationStorage::Seconds && ($unit === 'years' || $unit === 'months')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, int>  $parts
     */
    private function partsToCanonical(array $parts, int $daySeconds): int|string
    {
        if ($this->storeAs === DurationStorage::Seconds) {
            return CalendarUnitFormatter::toSeconds($parts, $daySeconds);
        }

        $effective = $this->normalizeOnBlur
            ? CalendarUnitFormatter::normalizeParts($parts, $this->units, $daySeconds)
            : $parts;

        return CalendarUnitFormatter::formatIsoDuration($effective);
    }

    private function parseNonNegativeInt(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw >= 0 ? $raw : null;
        }

        if (is_string($raw) && preg_match('/\A\d+\z/', $raw) === 1) {
            return (int) $raw;
        }

        return null;
    }

    private function boundToSeconds(int|string $bound, string $label): int
    {
        $daySeconds = $this->daySeconds();
        if (is_int($bound)) {
            if ($bound < 0) {
                throw new InvalidFieldConfigurationException("DurationInput [{$this->name}] {$label} bound must be non-negative.");
            }

            return $bound;
        }

        $parsed = CalendarUnitFormatter::parseIsoDuration($bound);
        if ($parsed === null) {
            throw new InvalidFieldConfigurationException("DurationInput [{$this->name}] {$label} bound [{$bound}] is not a valid ISO 8601 duration.");
        }

        return CalendarUnitFormatter::toComparableSeconds($parsed, $daySeconds);
    }

    private function daySeconds(): int
    {
        try {
            $container = Container::getInstance();
            if (! $container->bound('config')) {
                return 86_400;
            }

            $value = $container->make('config')->get('form-builder.calendar_units.duration_day_seconds', 86_400);

            return is_int($value) && $value > 0 ? $value : 86_400;
        } catch (\Throwable) {
            return 86_400;
        }
    }

    private function translate(string $key, string $fallback): string
    {
        try {
            if (function_exists('trans')) {
                $translated = trans($key);
                if (is_string($translated) && $translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly outside Laravel translator context.
        }

        return $fallback;
    }
}
