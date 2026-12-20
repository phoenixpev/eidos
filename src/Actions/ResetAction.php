<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

final class ResetAction extends AbstractAction
{
    private function __construct(string $label, string $name)
    {
        parent::__construct(
            name: $name,
            label: $label,
            loadingLabel: $label,
            variant: 'ghost',
        );
    }

    public static function make(?string $label = null, string $name = 'reset'): self
    {
        return new self($label ?? 'Reset', $name);
    }

    public function getType(): string
    {
        return 'reset';
    }

    /**
     * @param list<string> $fields
     */
    public function preserveFields(array $fields): static
    {
        $this->preserveFields = array_values($fields);

        return $this;
    }
}
