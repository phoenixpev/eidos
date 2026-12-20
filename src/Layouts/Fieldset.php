<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use Eidos\Forms\Support\IdHelper;

final class Fieldset extends AbstractContainer
{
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
        return 'fieldset';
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
            'columns' => $this->columns,
            'gap' => $this->gap,
        ];
    }
}
