<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

final class DiscardDraftAction extends AbstractAction
{
    private function __construct(string $label, string $name)
    {
        parent::__construct(
            name: $name,
            label: $label,
            loadingLabel: 'Discarding...',
            variant: 'ghost',
        );
    }

    public static function make(?string $label = null, string $name = 'discard_draft'): self
    {
        return new self($label ?? 'Discard draft', $name);
    }

    public function getType(): string
    {
        return 'discard_draft';
    }
}
