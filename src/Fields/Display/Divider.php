<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Display;

use Eidos\Forms\Fields\AbstractDisplayElement;

class Divider extends AbstractDisplayElement
{
    protected ?string $label = null;

    protected string $orientation = 'horizontal';

    public function getComponent(): string
    {
        return 'divider';
    }

    public function label(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function orientation(string $orientation): static
    {
        if (! in_array($orientation, ['horizontal', 'vertical'], true)) {
            throw new \InvalidArgumentException("Invalid divider orientation [{$orientation}].");
        }

        $this->orientation = $orientation;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'label' => $this->label,
            'orientation' => $this->orientation,
        ];
    }
}
