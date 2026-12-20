<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class Select extends AbstractOptionField
{
    protected bool $native = false;

    public function getComponent(): string
    {
        return 'select';
    }

    public function native(bool $native = true): static
    {
        $this->native = $native;

        return $this;
    }

    public function isNative(): bool
    {
        return $this->native;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'searchable' => $this->searchable,
            'clearable' => $this->clearable,
            'native' => $this->native,
        ];
    }
}
