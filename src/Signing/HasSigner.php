<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

/**
 * Attaches an optional signing role to a form field (`AbstractField`).
 */
trait HasSigner
{
    protected ?string $signerRole = null;

    public function signer(string $role): static
    {
        $trimmed = trim($role);
        $this->signerRole = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function getSignerRole(): ?string
    {
        return $this->signerRole;
    }
}
