<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class SegmentedControl extends AbstractOptionField
{
    protected bool $fullWidth = false;

    protected string $size = 'md';

    public function getComponent(): string
    {
        return 'segmented-control';
    }

    public function fullWidth(bool $fullWidth = true): static
    {
        $this->fullWidth = $fullWidth;

        return $this;
    }

    public function size(string $size): static
    {
        if (! in_array($size, ['sm', 'md', 'lg'], true)) {
            throw new \InvalidArgumentException("Invalid segmented control size [{$size}].");
        }

        $this->size = $size;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'fullWidth' => $this->fullWidth,
            'size' => $this->size,
        ];
    }
}
