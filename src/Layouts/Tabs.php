<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use InvalidArgumentException;

final class Tabs extends AbstractContainer
{
    /** @var list<'sm'|'md'|'lg'|'xl'> */
    public const ALLOWED_BREAKPOINTS = ['sm', 'md', 'lg', 'xl'];

    protected ?string $activeTab = null;

    /** @var 'sm'|'md'|'lg'|'xl'|null */
    protected ?string $collapseToAccordionOn = null;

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
        return 'tabs';
    }

    /**
     * @param  list<Tab>  $tabs
     */
    public function tabs(array $tabs): static
    {
        return $this->schema($tabs);
    }

    public function activeTab(?string $tab): static
    {
        $this->activeTab = $tab;

        return $this;
    }

    public function collapseToAccordionOn(?string $breakpoint = 'sm'): static
    {
        if ($breakpoint === null) {
            $this->collapseToAccordionOn = null;

            return $this;
        }

        $this->collapseToAccordionOn = match ($breakpoint) {
            'sm', 'md', 'lg', 'xl' => $breakpoint,
            default => throw new InvalidArgumentException(
                "Invalid Tabs collapseToAccordionOn breakpoint [{$breakpoint}]. Expected one of: ".implode(', ', self::ALLOWED_BREAKPOINTS).'.',
            ),
        };

        return $this;
    }

    /**
     * @return 'sm'|'md'|'lg'|'xl'|null
     */
    public function getCollapseToAccordionOn(): ?string
    {
        return $this->collapseToAccordionOn;
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        return [
            'activeTab' => $this->activeTab,
            'collapseToAccordionOn' => $this->collapseToAccordionOn,
        ];
    }
}
