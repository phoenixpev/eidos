<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Fields\Traits\HasModeration;

class TagInput extends AbstractOptionField
{
    use HasModeration;

    protected ?int $minTags = null;

    protected ?int $maxTags = null;

    protected bool $allowCustom = true;

    protected string $separator = ',';

    public function getComponent(): string
    {
        return 'tag-input';
    }

    public function minTags(?int $min): static
    {
        $this->minTags = $min !== null ? max(0, $min) : null;

        return $this;
    }

    public function maxTags(?int $max): static
    {
        $this->maxTags = $max !== null ? max(0, $max) : null;

        return $this;
    }

    public function allowCustom(bool $allow = true): static
    {
        $this->allowCustom = $allow;

        return $this;
    }

    public function separator(string $separator): static
    {
        $this->separator = $separator;

        return $this;
    }

    /**
     * @param  array<int|string, mixed>|class-string<\BackedEnum>  $suggestions
     */
    public function suggestions(array|string $suggestions): static
    {
        return $this->options($suggestions);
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

        if (! in_array('array', $rules, true)) {
            $rules[] = 'array';
        }

        if ($this->minTags !== null) {
            $rules[] = "min:{$this->minTags}";
        }

        if ($this->maxTags !== null) {
            $rules[] = "max:{$this->maxTags}";
        }

        return $rules;
    }

    protected function validatesAgainstStaticOptions(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'minTags' => $this->minTags,
            'maxTags' => $this->maxTags,
            'allowCustom' => $this->allowCustom,
            'separator' => $this->separator,
            'searchable' => $this->searchable,
        ];
    }
}
