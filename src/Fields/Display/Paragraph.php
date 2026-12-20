<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Display;

use Eidos\Forms\Fields\AbstractDisplayElement;

class Paragraph extends AbstractDisplayElement
{
    protected string $text = '';

    protected bool $muted = false;

    protected string $size = 'base';

    public function getComponent(): string
    {
        return 'paragraph';
    }

    public function text(string $text): static
    {
        $this->text = $text;

        return $this;
    }

    public function muted(bool $muted = true): static
    {
        $this->muted = $muted;

        return $this;
    }

    public function size(string $size): static
    {
        if (! in_array($size, ['sm', 'base', 'lg'], true)) {
            throw new \InvalidArgumentException("Invalid paragraph size [{$size}].");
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
            'text' => $this->text,
            'muted' => $this->muted,
            'size' => $this->size,
        ];
    }
}
