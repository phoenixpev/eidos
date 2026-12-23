<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Fields\Traits\HasModeration;

class Textarea extends AbstractField
{
    use HasModeration;

    protected int $rows = 4;

    protected ?int $cols = null;

    protected ?int $minLength = null;

    protected ?int $maxLength = null;

    protected bool $autoResize = false;

    protected bool $showCharacterCount = false;

    public function getComponent(): string
    {
        return 'textarea';
    }

    public function rows(int $rows): static
    {
        $this->rows = max(1, $rows);

        return $this;
    }

    public function cols(?int $cols): static
    {
        $this->cols = $cols !== null ? max(1, $cols) : null;

        return $this;
    }

    public function minLength(?int $length): static
    {
        $this->minLength = $length !== null ? max(0, $length) : null;

        return $this;
    }

    public function maxLength(?int $length): static
    {
        $this->maxLength = $length !== null ? max(0, $length) : null;

        return $this;
    }

    public function autoResize(bool $autoResize = true): static
    {
        $this->autoResize = $autoResize;

        return $this;
    }

    public function showCharacterCount(bool $show = true): static
    {
        $this->showCharacterCount = $show;

        return $this;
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

        if (! in_array('string', $rules, true)) {
            $rules[] = 'string';
        }

        if ($this->minLength !== null) {
            $rules[] = "min:{$this->minLength}";
        }

        if ($this->maxLength !== null) {
            $rules[] = "max:{$this->maxLength}";
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'rows' => $this->rows,
            'cols' => $this->cols,
            'minLength' => $this->minLength,
            'maxLength' => $this->maxLength,
            'autoResize' => $this->autoResize,
            'showCharacterCount' => $this->showCharacterCount,
        ];
    }
}
