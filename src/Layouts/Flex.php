<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use InvalidArgumentException;

final class Flex extends AbstractContainer
{
    private const DIRECTIONS = ['row', 'col'];

    private const ALIGNMENTS = ['start', 'center', 'end', 'stretch', 'baseline'];

    private const JUSTIFICATIONS = ['start', 'center', 'end', 'between', 'around'];

    protected string $direction = 'row';

    protected string $align = 'stretch';

    protected string $justify = 'start';

    protected bool $wrap = false;

    protected int $gap = 4;

    private function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public static function make(string $name = ''): self
    {
        return new self($name);
    }

    public function getComponent(): string
    {
        return 'flex';
    }

    public function direction(string $direction): static
    {
        if (! in_array($direction, self::DIRECTIONS, true)) {
            throw new InvalidArgumentException("Invalid flex direction [{$direction}].");
        }

        $this->direction = $direction;

        return $this;
    }

    public function align(string $align): static
    {
        if (! in_array($align, self::ALIGNMENTS, true)) {
            throw new InvalidArgumentException("Invalid flex alignment [{$align}].");
        }

        $this->align = $align;

        return $this;
    }

    public function justify(string $justify): static
    {
        if (! in_array($justify, self::JUSTIFICATIONS, true)) {
            throw new InvalidArgumentException("Invalid flex justification [{$justify}].");
        }

        $this->justify = $justify;

        return $this;
    }

    public function wrap(bool $wrap = true): static
    {
        $this->wrap = $wrap;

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
            'direction' => $this->direction,
            'align' => $this->align,
            'justify' => $this->justify,
            'wrap' => $this->wrap,
            'gap' => $this->gap,
        ];
    }
}
