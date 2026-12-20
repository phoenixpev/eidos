<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Display;

use Eidos\Forms\Fields\AbstractDisplayElement;

class Heading extends AbstractDisplayElement
{
    protected string $text = '';

    protected ?int $level = null;

    protected ?string $description = null;

    public function getComponent(): string
    {
        return 'heading';
    }

    public function text(string $text): static
    {
        $this->text = $text;

        return $this;
    }

    public function level(?int $level): static
    {
        $this->level = $level !== null ? max(1, min(6, $level)) : null;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description;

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
            'level' => $this->level,
            'description' => $this->description,
        ];
    }
}
