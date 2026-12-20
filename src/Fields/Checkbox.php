<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class Checkbox extends AbstractOptionField
{
    protected bool $inline = false;

    protected ?string $description = null;

    protected mixed $checkedValue = true;

    protected mixed $uncheckedValue = false;

    public function getComponent(): string
    {
        return 'checkbox';
    }

    public function inline(bool $inline = true): static
    {
        $this->inline = $inline;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function checkedValue(mixed $value): static
    {
        $this->checkedValue = $value;

        return $this;
    }

    public function uncheckedValue(mixed $value): static
    {
        $this->uncheckedValue = $value;

        return $this;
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
            'inline' => $this->inline,
            'description' => $this->resolveLocalized($this->description),
            'checkedValue' => $this->checkedValue,
            'uncheckedValue' => $this->uncheckedValue,
        ];
    }
}
