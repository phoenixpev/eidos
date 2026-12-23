<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use Eidos\Forms\Support\IdHelper;

final class Section extends AbstractContainer
{
    protected bool $collapsible = false;

    protected bool $collapsed = false;

    protected bool $lazy = false;

    /** @var array<string, int>|null */
    protected ?array $columns = null;

    protected int $gap = 4;

    private function __construct(string $label = '', string $name = '')
    {
        $this->label = $label !== '' ? $label : null;
        $this->name = $name !== '' ? $name : ($label !== '' ? IdHelper::slug($label) : '');
    }

    public static function make(string $label = '', string $name = ''): self
    {
        return new self($label, $name);
    }

    public function getComponent(): string
    {
        return 'section';
    }

    public function collapsible(bool $collapsible = true): static
    {
        $this->collapsible = $collapsible;

        return $this;
    }

    public function collapsed(bool $collapsed = true): static
    {
        $this->collapsed = $collapsed;

        return $this;
    }

    public function lazy(bool $enabled = true): static
    {
        $this->lazy = $enabled;

        return $this;
    }

    public function isLazy(): bool
    {
        return $this->lazy;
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
        $props = [
            'collapsible' => $this->collapsible,
            'collapsed' => $this->collapsed,
            'columns' => $this->columns,
            'gap' => $this->gap,
        ];

        if ($this->lazy) {
            $props['lazy'] = true;
        }

        return $props;
    }
}
