<?php

declare(strict_types=1);

namespace App\Fields;

use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Fields\AbstractField;

final class StarRatingField extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema
{
    protected int $max = 5;

    public function getComponent(): string
    {
        return 'star-rating';
    }

    public function max(int $max = 5): static
    {
        $this->max = max(1, $max);

        return $this;
    }

    public function getMax(): int
    {
        return $this->max;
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

        if (! in_array('integer', $rules, true)) {
            $rules[] = 'integer';
        }

        if (! in_array('min:1', $rules, true)) {
            $rules[] = 'min:1';
        }

        $maxRule = "max:{$this->max}";
        if (! in_array($maxRule, $rules, true)) {
            $rules[] = $maxRule;
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        return [
            'type' => 'integer',
            'minimum' => 1,
            'maximum' => $this->max,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        return abs($seed % $this->max) + 1;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'max' => $this->max,
        ];
    }
}
