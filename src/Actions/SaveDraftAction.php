<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

final class SaveDraftAction extends AbstractAction
{
    private function __construct(string $label, string $name)
    {
        parent::__construct(
            name: $name,
            label: $label,
            loadingLabel: 'Saving...',
            variant: 'outline',
        );
    }

    public static function make(?string $label = null, string $name = 'save_draft'): self
    {
        return new self($label ?? 'Save draft', $name);
    }

    public function getType(): string
    {
        return 'save_draft';
    }
}
