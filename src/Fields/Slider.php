<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;

class Slider extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    protected float|int $min = 0;

    protected float|int $max = 100;

    protected float|int $step = 1;

    protected bool $range = false;

    protected bool $showTooltip = false;

    /** @var array<int|string, string>|list<int|float|array{value: int|float, label?: string}> */
    protected array $marks = [];

    public function getComponent(): string
    {
        return 'slider';
    }

    public function min(float|int $min = 0): static
    {
        $this->min = $min;

        return $this;
    }

    public function getMin(): float|int
    {
        return $this->min;
    }

    public function max(float|int $max = 100): static
    {
        $this->max = $max;

        return $this;
    }

    public function getMax(): float|int
    {
        return $this->max;
    }

    public function step(float|int $step = 1): static
    {
        $this->step = $step;

        return $this;
    }

    public function getStep(): float|int
    {
        return $this->step;
    }

    public function range(bool $range = true): static
    {
        $this->range = $range;

        return $this;
    }

    public function isRange(): bool
    {
        return $this->range;
    }

    public function showTooltip(bool $show = true): static
    {
        $this->showTooltip = $show;

        return $this;
    }

    public function showsTooltip(): bool
    {
        return $this->showTooltip;
    }

    /**
     * @param  array<int|string, string>|list<int|float|array{value: int|float, label?: string}>  $marks
     */
    public function marks(array $marks): static
    {
        $this->marks = $marks;

        return $this;
    }

    /**
     * @return array<int|string, string>|list<int|float|array{value: int|float, label?: string}>
     */
    public function getMarks(): array
    {
        return $this->marks;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if ($this->range) {
            if (! in_array('array', $rules, true)) {
                $rules[] = 'array';
            }

            if (! in_array('size:2', $rules, true)) {
                $rules[] = 'size:2';
            }

            $min = $this->min;
            $max = $this->max;

            $rules[] = static function (string $attribute, mixed $value, Closure $fail) use ($min, $max): void {
                if (! is_array($value)) {
                    return;
                }

                if (! array_is_list($value) || ! array_key_exists(0, $value) || ! array_key_exists(1, $value)) {
                    $fail("The {$attribute} field must be a range of two numbers.");

                    return;
                }

                if (! is_numeric($value[0]) || ! is_numeric($value[1])) {
                    $fail("The {$attribute} values must be numeric.");

                    return;
                }

                $low = (float) $value[0];
                $high = (float) $value[1];

                if (! is_finite($low) || ! is_finite($high)) {
                    $fail("The {$attribute} values must be finite numbers.");

                    return;
                }

                if ($low < $min || $low > $max || $high < $min || $high > $max) {
                    $fail("The {$attribute} values must be between {$min} and {$max}.");

                    return;
                }

                if ($low > $high) {
                    $fail("The {$attribute} start value must be less than or equal to the end value.");
                }
            };

            return $rules;
        }

        if (! in_array('numeric', $rules, true)) {
            $rules[] = 'numeric';
        }

        $min = $this->min;
        $max = $this->max;

        $rules[] = static function (string $attribute, mixed $value, Closure $fail) use ($min, $max): void {
            if (! is_numeric($value)) {
                return;
            }

            $numeric = (float) $value;
            if (! is_finite($numeric)) {
                $fail("The {$attribute} field must be a finite number.");

                return;
            }

            if ($numeric < $min || $numeric > $max) {
                $fail("The {$attribute} field must be between {$min} and {$max}.");
            }
        };

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        $numberSchema = [
            'type' => 'number',
            'minimum' => $this->min,
            'maximum' => $this->max,
        ];

        if ($this->range) {
            return [
                'type' => 'array',
                'items' => $numberSchema,
                'minItems' => 2,
                'maxItems' => 2,
            ];
        }

        return $numberSchema;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        if (! is_finite((float) $this->min) || ! is_finite((float) $this->max) || $this->min >= $this->max) {
            return $this->range ? [$this->min, $this->min] : $this->min;
        }

        $step = is_finite((float) $this->step) && $this->step > 0 ? $this->step : 1;

        if ($this->range) {
            $low = $this->min + $step;
            $high = $this->max - $step;

            if ($low <= $high) {
                return [$this->normalizeNumber($low), $this->normalizeNumber($high)];
            }

            return [$this->normalizeNumber($this->min), $this->normalizeNumber($this->max)];
        }

        $midpoint = $this->min + (($this->max - $this->min) / 2);
        $steps = round(($midpoint - $this->min) / $step);
        $snapped = min($this->max, max($this->min, $this->min + ($steps * $step)));

        return $this->normalizeNumber($snapped);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{
     *     rule: string,
     *     severity: 'error'|'warning',
     *     path: string|null,
     *     message: string,
     *     meta: array<string, mixed>,
     * }>
     */
    public function lintIssues(string $path, array $context = []): array
    {
        $issues = [];

        if (! is_finite((float) $this->min) || ! is_finite((float) $this->max)) {
            $issues[] = [
                'rule' => 'invalid_slider_bounds',
                'severity' => 'error',
                'path' => $path,
                'message' => "Slider field [{$path}] min and max must be finite numbers.",
                'meta' => [
                    'min' => $this->min,
                    'max' => $this->max,
                ],
            ];
        } elseif ($this->min >= $this->max) {
            $issues[] = [
                'rule' => 'invalid_slider_range',
                'severity' => 'error',
                'path' => $path,
                'message' => "Slider field [{$path}] min ({$this->min}) must be less than max ({$this->max}).",
                'meta' => [
                    'min' => $this->min,
                    'max' => $this->max,
                ],
            ];
        }

        if (! is_finite((float) $this->step) || $this->step <= 0) {
            $issues[] = [
                'rule' => 'invalid_slider_step',
                'severity' => 'error',
                'path' => $path,
                'message' => "Slider field [{$path}] step ({$this->step}) must be greater than zero.",
                'meta' => [
                    'step' => $this->step,
                ],
            ];
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'min' => $this->min,
            'max' => $this->max,
            'step' => $this->step,
            'range' => $this->range,
            'showTooltip' => $this->showTooltip,
            'marks' => $this->marks,
        ];
    }

    private function normalizeNumber(float|int $value): float|int
    {
        $rounded = round((float) $value, 10) + 0.0;

        if (is_int($this->min) && is_int($this->step) && (float) (int) $rounded === $rounded) {
            return (int) $rounded;
        }

        return $rounded;
    }
}
