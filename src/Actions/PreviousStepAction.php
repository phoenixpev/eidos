<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

final class PreviousStepAction extends AbstractAction
{
    private function __construct(string $label, string $name)
    {
        parent::__construct(
            name: $name,
            label: $label,
            loadingLabel: $label,
            variant: 'outline',
        );
    }

    public static function make(?string $label = null, string $name = 'previous_step'): self
    {
        return new self($label ?? 'Back', $name);
    }

    public function getType(): string
    {
        return 'previous_step';
    }
}
