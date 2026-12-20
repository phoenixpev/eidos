<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class Toggle extends AbstractOptionField
{
    protected ?string $onLabel = null;

    protected ?string $offLabel = null;

    protected bool $inline = false;

    protected ?string $description = null;

    public function getComponent(): string
    {
        return 'toggle';
    }

    public function onLabel(?string $label): static
    {
        $this->onLabel = $label;

        return $this;
    }

    public function offLabel(?string $label): static
    {
        $this->offLabel = $label;

        return $this;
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
            'onLabel' => $this->resolveLocalized($this->onLabel),
            'offLabel' => $this->resolveLocalized($this->offLabel),
            'inline' => $this->inline,
            'description' => $this->resolveLocalized($this->description),
        ];
    }
}
