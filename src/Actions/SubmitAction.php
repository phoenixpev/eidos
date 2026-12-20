<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

use Eidos\Forms\Enums\PostSubmitBehavior;

final class SubmitAction extends AbstractAction
{
    private function __construct(string $label, string $name)
    {
        parent::__construct(
            name: $name,
            label: $label,
            loadingLabel: 'Submitting...',
            variant: 'primary',
        );

        $this->postSubmit = PostSubmitBehavior::Redirect;
    }

    public static function make(?string $label = null, string $name = 'submit'): self
    {
        return new self($label ?? 'Submit', $name);
    }

    public function getType(): string
    {
        return 'submit';
    }

    /**
     * @param list<string> $preserveFields
     * @param list<string> $reloadOnly
     */
    public function afterSubmit(
        PostSubmitBehavior $behavior,
        array $preserveFields = [],
        array $reloadOnly = [],
    ): static {
        $this->postSubmit = $behavior;
        $this->preserveFields = array_values($preserveFields);
        $this->reloadOnly = array_values($reloadOnly);

        return $this;
    }
}
