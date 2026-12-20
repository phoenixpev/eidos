<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class RadioGroup extends AbstractOptionField
{
    protected int $columns = 1;

    protected string $direction = 'vertical';

    protected bool $card = false;

    public function getComponent(): string
    {
        return 'radio-group';
    }

    public function columns(int $columns): static
    {
        $this->columns = max(1, min(12, $columns));

        return $this;
    }

    public function direction(string $direction): static
    {
        if (! in_array($direction, ['vertical', 'horizontal'], true)) {
            throw new \InvalidArgumentException("Invalid direction [{$direction}]. Expected 'vertical' or 'horizontal'.");
        }

        $this->direction = $direction;

        return $this;
    }

    public function card(bool $card = true): static
    {
        $this->card = $card;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'columns' => $this->columns,
            'direction' => $this->direction,
            'orientation' => $this->direction,
            'card' => $this->card,
            'layout' => $this->card ? 'cards' : 'list',
        ];
    }
}
