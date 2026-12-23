<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Eidos\Forms\Support\CalendarUnitFormatter;
use Illuminate\Container\Container;

class MonthPicker extends AbstractField
{
    protected ?string $minMonth = null;

    protected ?string $maxMonth = null;

    protected ?bool $native = null;

    public function getComponent(): string
    {
        return 'month';
    }

    public function minMonth(?string $month): static
    {
        if ($month !== null && ! CalendarUnitFormatter::isValidYearMonth($month)) {
            throw new InvalidFieldConfigurationException("MonthPicker [{$this->name}] minMonth [{$month}] must use YYYY-MM format.");
        }

        $this->minMonth = $month;

        return $this;
    }

    public function maxMonth(?string $month): static
    {
        if ($month !== null && ! CalendarUnitFormatter::isValidYearMonth($month)) {
            throw new InvalidFieldConfigurationException("MonthPicker [{$this->name}] maxMonth [{$month}] must use YYYY-MM format.");
        }

        $this->maxMonth = $month;

        return $this;
    }

    public function native(?bool $native = true): static
    {
        $this->native = $native;

        return $this;
    }

    public function getMinMonth(): ?string
    {
        return $this->minMonth;
    }

    public function getMaxMonth(): ?string
    {
        return $this->maxMonth;
    }

    public function isNative(): bool
    {
        if ($this->native !== null) {
            return $this->native;
        }

        try {
            $container = Container::getInstance();
            if ($container->bound('config')) {
                return (bool) $container->make('config')->get('form-builder.calendar_units.month_native', false);
            }
        } catch (\Throwable) {
            // Default to accessible custom popover picker.
        }

        return false;
    }

    public function assertValidConfiguration(): void
    {
        if ($this->minMonth !== null && $this->maxMonth !== null && strcmp($this->minMonth, $this->maxMonth) > 0) {
            throw new InvalidFieldConfigurationException(
                "MonthPicker [{$this->name}] minMonth [{$this->minMonth}] cannot be after maxMonth [{$this->maxMonth}]."
            );
        }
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

        if (! in_array('date_format:Y-m', $rules, true)) {
            $rules[] = 'date_format:Y-m';
        }

        $min = $this->minMonth;
        $max = $this->maxMonth;
        if ($min !== null || $max !== null) {
            $rules[] = function (string $attribute, mixed $value, Closure $fail) use ($min, $max): void {
                if (! is_string($value) || ! CalendarUnitFormatter::isValidYearMonth($value)) {
                    return;
                }

                if ($min !== null && strcmp($value, $min) < 0) {
                    $fail($this->translate('form-builder::validation.month.min', "Must not be before {$min}."));
                }

                if ($max !== null && strcmp($value, $max) > 0) {
                    $fail($this->translate('form-builder::validation.month.max', "Must not be after {$max}."));
                }
            };
        }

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
            'month' => [
                'min' => $this->minMonth,
                'max' => $this->maxMonth,
                'native' => $this->isNative(),
            ],
        ];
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
            // Fall back outside Laravel translator context.
        }

        return $fallback;
    }
}
