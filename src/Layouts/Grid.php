<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

final class Grid extends AbstractContainer
{
    /** @var array<string, int> */
    protected array $columns = ['default' => 12];

    protected int $gap = 4;

    /**
     * @param  int|array<string, int>  $columns
     */
    private function __construct(int|array $columns = 12, string $name = '')
    {
        $this->columns($columns);
        $this->name = $name;
    }

    /**
     * @param  int|array<string, int>  $columns
     */
    public static function make(int|array $columns = 12, string $name = ''): self
    {
        return new self($columns, $name);
    }

    public function getComponent(): string
    {
        return 'grid';
    }

    /**
     * @param  int|array<string, int>  $columns
     */
    public function columns(int|array $columns): static
    {
        $this->columns = $this->normalizeResponsiveValue($columns, allowFull: false) ?? ['default' => 12];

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
            'columns' => $this->columns,
            'gap' => $this->gap,
        ];
    }
}
