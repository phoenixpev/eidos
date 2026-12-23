<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Eidos\Forms\Duplicates\DuplicateCheck;

trait HasDuplicateCheck
{
    protected ?DuplicateCheck $duplicateCheck = null;

    public function duplicateCheck(DuplicateCheck $check): static
    {
        $this->duplicateCheck = $check;

        return $this;
    }

    public function getDuplicateCheck(): ?DuplicateCheck
    {
        return $this->duplicateCheck;
    }

    public function hasDuplicateCheck(): bool
    {
        return $this->duplicateCheck !== null;
    }
}
