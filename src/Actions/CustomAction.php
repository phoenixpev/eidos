<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

final class CustomAction extends AbstractAction
{
    private function __construct(string $name, string $label)
    {
        parent::__construct(
            name: $name,
            label: $label,
            loadingLabel: $label,
            variant: 'secondary',
        );
    }

    public static function make(string $name, ?string $label = null): self
    {
        $resolvedLabel = $label ?? ucfirst(str_replace(['_', '-'], ' ', $name));

        return new self($name, $resolvedLabel);
    }

    public function getType(): string
    {
        return 'custom';
    }
}
