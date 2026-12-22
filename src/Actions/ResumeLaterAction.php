<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

/**
 * Triggers the guest save-and-resume dialog for unauthenticated respondents
 * (or behaves as a standard draft save when authenticated).
 *
 * Note: `SaveDraftAction` is `final`, so `ResumeLaterAction` extends `AbstractAction` directly.
 */
final class ResumeLaterAction extends AbstractAction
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

    public static function make(?string $label = null, string $name = 'resume_later'): self
    {
        return new self($label ?? 'Save and continue later', $name);
    }

    public function getType(): string
    {
        return 'resume_later';
    }
}
