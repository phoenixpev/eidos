<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

final class NextStepAction extends AbstractAction
{
    private function __construct(string $label, string $name)
    {
        parent::__construct(
            name: $name,
            label: $label,
            loadingLabel: 'Validating...',
            variant: 'primary',
        );
    }

    public static function make(?string $label = null, string $name = 'next_step'): self
    {
        return new self($label ?? 'Next', $name);
    }

    public function getType(): string
    {
        return 'next_step';
    }
}
