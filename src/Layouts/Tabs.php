<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

final class Tabs extends AbstractContainer
{
    protected ?string $activeTab = null;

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

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        return [
            'activeTab' => $this->activeTab,
        ];
    }
}
