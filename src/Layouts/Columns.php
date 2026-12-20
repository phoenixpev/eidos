<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

final class Columns extends AbstractContainer
{
    /** @var array<string, int> */
    protected array $columns = ['default' => 2];

    /** @var list<int>|null */
    protected ?array $ratios = null;

    protected int $gap = 4;

    /**
     * @param int|array<string, int> $count
     */
    private function __construct(int|array $count = 2, string $name = '')
    {
        $this->columns($count);
        $this->name = $name;
    }

    /**
     * @param int|array<string, int> $count
     */
    public static function make(int|array $count = 2, string $name = ''): self
    {
        return new self($count, $name);
    }

    public function getComponent(): string
    {
        return 'columns';
    }

    /**
     * @param int|array<string, int> $count
     */
    public function columns(int|array $count): static
    {
        $this->columns = $this->normalizeResponsiveValue($count, allowFull: false) ?? ['default' => 2];

        return $this;
    }

    /**
     * @param list<int>|null $ratios
     */
    public function ratios(?array $ratios): static
    {
        $this->ratios = $ratios !== null ? array_values($ratios) : null;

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
            'ratios' => $this->ratios,
        ];
    }
}
