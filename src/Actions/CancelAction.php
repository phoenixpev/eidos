<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

final class CancelAction extends AbstractAction
{
    private function __construct(string $label, ?string $url, string $name)
    {
        parent::__construct(
            name: $name,
            label: $label,
            loadingLabel: $label,
            variant: 'outline',
        );

        $this->url = $url;
    }

    public static function make(?string $label = null, ?string $url = null, string $name = 'cancel'): self
    {
        return new self($label ?? 'Cancel', $url, $name);
    }

    public function getType(): string
    {
        return 'cancel';
    }
}
