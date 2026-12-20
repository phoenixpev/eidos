<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

final class Group extends AbstractContainer
{
    protected ?string $prefix = null;

    protected ?string $relationship = null;

    /** @var array<string, int>|null */
    protected ?array $columns = null;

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
        return 'group';
    }

    public function prefix(?string $prefix): static
    {
        $this->prefix = $prefix !== '' ? $prefix : null;

        return $this;
    }

    public function getPrefix(): ?string
    {
        return $this->prefix;
    }

    /**
     * Bind this group to a singular Eloquent relationship (`hasOne` / `morphOne`).
     */
    public function relationship(?string $relationship): static
    {
        $this->relationship = $relationship !== '' ? $relationship : null;

        return $this;
    }

    public function getRelationship(): ?string
    {
        return $this->relationship;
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
