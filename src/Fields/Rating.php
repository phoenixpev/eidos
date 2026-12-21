<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;

class Rating extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    /** @var list<string> */
    public const ALLOWED_ICONS = ['star', 'heart', 'circle'];

    protected int $max = 5;

    protected bool $allowHalf = false;

    protected ?string $icon = 'star';

    protected bool $clearable = true;

    public function getComponent(): string
    {
        return 'rating';
    }

    public function max(int $max = 5): static
    {
        $this->max = $max;

        return $this;
    }

    public function getMax(): int
    {
        return $this->max;
    }

    public function allowHalf(bool $allow = true): static
    {
        $this->allowHalf = $allow;

        return $this;
    }

    public function allowsHalf(): bool
    {
        return $this->allowHalf;
    }

    public function icon(?string $icon = 'star'): static
    {
        $this->icon = $icon ?? 'star';

        return $this;
    }

    public function getIcon(): string
    {
        return $this->icon ?? 'star';
    }

    public function clearable(bool $clearable = true): static
    {
        $this->clearable = $clearable;

        return $this;
    }

    public function isClearable(): bool
    {
        return $this->clearable;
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

        if (! in_array('numeric', $rules, true)) {
            $rules[] = 'numeric';
        }

        $min = $this->allowHalf ? 0.5 : 1;
        $max = $this->max;
        $step = $this->allowHalf ? 0.5 : 1.0;

        $rules[] = static function (string $attribute, mixed $value, Closure $fail) use ($min, $max, $step): void {
            if (! is_numeric($value)) {
                return;
            }

            $numeric = (float) $value;
            if (! is_finite($numeric)) {
                $fail("The {$attribute} field must be a valid rating.");

                return;
            }

            if ($numeric < $min || $numeric > $max) {
                $fail("The {$attribute} field must be between {$min} and {$max}.");

                return;
            }

            $scaled = $numeric / $step;
            if (abs($scaled - round($scaled)) > 1e-9) {
                $stepLabel = $step === 0.5 ? '0.5' : '1';
                $fail("The {$attribute} field must be a multiple of {$stepLabel}.");
            }
        };

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        return [
            'type' => $this->allowHalf ? 'number' : 'integer',
            'minimum' => $this->allowHalf ? 0.5 : 1,
            'maximum' => $this->max,
            'multipleOf' => $this->allowHalf ? 0.5 : 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        return min(4, max(1, $this->max));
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

        if ($this->max < 1) {
            $issues[] = [
                'rule' => 'invalid_rating_max',
                'severity' => 'error',
                'path' => $path,
                'message' => "Rating field [{$path}] max ({$this->max}) must be at least 1.",
                'meta' => [
                    'max' => $this->max,
                ],
            ];
        }

        $icon = $this->getIcon();
        if (! in_array($icon, self::ALLOWED_ICONS, true)) {
            $issues[] = [
                'rule' => 'invalid_rating_icon',
                'severity' => 'error',
                'path' => $path,
                'message' => "Rating field [{$path}] icon [{$icon}] is invalid. Allowed icons: ".implode(', ', self::ALLOWED_ICONS).'.',
                'meta' => [
                    'icon' => $icon,
                    'allowed' => self::ALLOWED_ICONS,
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
            'max' => $this->max,
            'allowHalf' => $this->allowHalf,
            'icon' => $this->getIcon(),
            'clearable' => $this->clearable,
        ];
    }
}
