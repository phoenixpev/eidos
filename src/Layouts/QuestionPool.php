<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use InvalidArgumentException;

final class QuestionPool extends AbstractContainer
{
    /** @var int|array<string, int>|null */
    protected int|array|null $draw = null;

    protected bool $keepOrder = false;

    protected ?string $heading = null;

    /** @var array<string, int>|null */
    protected ?array $columns = null;

    protected int $gap = 4;

    private function __construct(string $name, ?string $heading = null)
    {
        $this->name = $name;
        $this->heading = $heading;
        $this->label = $heading;
    }

    public static function make(string $name, ?string $heading = null): self
    {
        return new self($name, $heading);
    }

    public function getComponent(): string
    {
        return 'question-pool';
    }

    public function heading(string $heading): static
    {
        $this->heading = $heading;
        $this->label = $heading;

        return $this;
    }

    public function getHeading(): ?string
    {
        return $this->heading;
    }

    /**
     * @param  int|array<string, int>  $count
     */
    public function draw(int|array $count): static
    {
        if (is_int($count)) {
            if ($count < 0) {
                throw new InvalidArgumentException("QuestionPool [{$this->name}] draw count must be non-negative.");
            }

            $this->draw = $count;

            return $this;
        }

        $normalized = [];
        foreach ($count as $tag => $tagCount) {
            $tagKey = trim($tag);
            if ($tagKey === '' || $tagCount < 0) {
                throw new InvalidArgumentException("QuestionPool [{$this->name}] draw tag counts must use non-empty tags and non-negative integers.");
            }
            $normalized[$tagKey] = $tagCount;
        }

        $this->draw = $normalized;

        return $this;
    }

    /**
     * @return int|array<string, int>|null
     */
    public function getDraw(): int|array|null
    {
        return $this->draw;
    }

    public function keepOrder(bool $keep = true): static
    {
        $this->keepOrder = $keep;

        return $this;
    }

    public function shouldKeepOrder(): bool
    {
        return $this->keepOrder;
    }

    /**
     * @param  int|array<string, int>|null  $columns
     */
    public function columns(int|array|null $columns): static
    {
        $this->columns = $this->normalizeResponsiveValue($columns, allowFull: false);

        return $this;
    }

    public function gap(int $gap): static
    {
        $this->gap = $gap;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        return [
            'heading' => $this->heading,
            'draw' => $this->draw,
            'keepOrder' => $this->keepOrder,
            'columns' => $this->columns,
            'gap' => $this->gap,
        ];
    }
}
